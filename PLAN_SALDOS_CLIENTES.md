# Plan de Implementación — Módulo Saldos Clientes y Consolidación a PowerSales (`BranchId = 99`)

**Fecha:** 2026-12-30  
**Estado:** IMPLEMENTADO Y VERIFICADO EN `--dry-run` (pendiente corte en Proteo y arranque del watcher continuo)  
**Responsables:** Equipo Unidata / Integración Proteo–PowerSales

---

## 1. Objetivo

Con la incorporación de una nueva sucursal adicional a `AIESA`, el objetivo es que **Unidata** centralice y sincronice los saldos de los clientes de todas las sucursales con conexión activa:

1. **Módulo visual `/clientes/saldos` ("Saldos Clientes"):**
   - Todo cliente presente en **Lista de Clientes** (`clientes_maestro`) debe aparecer en **Saldos Clientes**.
   - Mostrar: **`IDGlobal`**, **`RFC`**, **`Razón Social`**, **una columna dinámica con el saldo en cada sucursal activa** y, en la última columna, el **`Saldo Total`** (suma de todas las sucursales).
2. **Detección automática de cambios de saldo (trigger `cambios`):**
   - Cuando cambie el `Saldo_Actual` de un cliente en cualquier sucursal conectada (registrado por el trigger de Magic en la tabla `cambios`), Unidata recalcula el saldo acumulado de ese cliente en todas las sucursales activas.
3. **Envío consolidado a PowerSales (`BranchId = 99`):**
   - En lugar de que **Proteo** envíe un `POST /customers` por sucursal (`BranchId = 9`, etc.) con saldo parcial, **Unidata** enviará un único `POST /customers` consolidado con **`BranchId = 99`** y **`AccountBalance = suma total de saldos`**.

---

## 2. Diagnóstico de Proteo (`C:\xampp\htdocs\Proteo`) y Convivencia Segura

Antes de diseñar la integración se auditó el backend de Proteo (`backend/src/processor.js`, `binlog.js`, `db.js`, `config.js`, `handlers/cliente.js`).

### 2.1 Qué envía hoy Proteo y cuándo se dispara
Proteo monitorea la tabla `Cambios` de cada sucursal por **dos mecanismos simultáneos**:
- **Binlog MySQL en tiempo real** (`binlog.js`, evento `WriteRows` sobre `Cambios`).
- **Poller de respaldo** cada **5 segundos** (`SELECT id, tabla FROM Cambios WHERE sincronizado = 0`).

Los 5 handlers activos en Proteo (`processor.js`):
| Tabla en `Cambios` | Prioridad | Endpoint PowerSales | Función |
| :--- | :---: | :--- | :--- |
| **`clientes`** | 1 | `POST /customers` | Envía ficha del cliente con `Saldo_Actual` de **esa sola sucursal** y `BranchId = PS_BRANCH_ID` (ej. `9` en AIESA). **Este flujo pasará a Unidata.** |
| **`surtidopedido`** | 1 | Estatus de pedido | Surtido de pedidos (`FULLY_PICKED` / `PARTIALLY_PICKED`). **Se queda en Proteo.** |
| **`articuloalm`** | 2 | `POST /warehouseinventory` | Existencias por almacén. **Se queda en Proteo.** |
| **`tipocamb`** | 3 | `POST /currencyexchange` | Tipo de cambio USD/MXN. **Se queda en Proteo.** |
| **`articulo`** | 4 | `/products`, `/pricelists*`, descuentos | Catálogo de productos. **Se queda en Proteo.** |

### 2.2 Hallazgo crítico: por qué Unidata NO debe competir por `sincronizado = 0`
En `Proteo/backend/src/processor.js` (líneas 123–128):
```js
if (!config.isTablaActiva(tabla)) {
  console.log(`[PROC] Tabla '${tabla}' inactiva, omitiendo #${cambioId}`);
  await markSynced(cambioId).catch(() => {});
  return;
}
```
- **Incluso cuando `'clientes'` se desactiva en `tablas_activas` de Proteo**, Proteo sigue ejecutando `markSynced(cambioId)` en milisegundos (`UPDATE Cambios SET sincronizado = 1 ...`).
- Si Unidata leyera `WHERE sincronizado = 0`, Proteo siempre le ganaría la carrera y Unidata perdería los eventos.
- **Ventaja detectada en `Proteo/backend/src/db.js`:** `markSynced()` hace `UPDATE` (no `DELETE`), por lo que todas las filas permanecen en `Cambios` con su `id` autoincremental intacto.

### 2.3 Estrategia acordada (cero invasiva con Proteo)
- **Unidata leerá `cambios` en modo solo lectura usando su propio puntero (`ultimo_cambio_id`) por sucursal:**
  ```sql
  SELECT * FROM cambios
  WHERE id > :ultimo_id
    AND tabla = 'clientes'
    AND FIND_IN_SET('Saldo_Actual', REPLACE(campos_modificados, ' ', '')) > 0
  ORDER BY id ASC
  ```
- Unidata **nunca modifica** la tabla `cambios` ni interfiere con el Binlog, el Poller ni los demás handlers de Proteo (`surtidopedido`, `articuloalm`, `tipocamb`, `articulo`).
- Al momento del corte a producción, en Proteo únicamente se desactiva `'clientes'` en `tablas_activas` (sin tocar código de Proteo): Proteo deja de mandar `POST /customers` con `BranchId = 9` y sigue limpiando su cola con `sincronizado = 1`, mientras Unidata procesa cada cambio por `id > ultimo_id` y envía el `POST /customers` consolidado con `BranchId = 99`.

---

## 3. Arquitectura a Implementar en Unidata

### 3.1 Base de datos (nueva migración en `unidata`)
1. **Tabla `clientes_saldos_sucursal` (diseño dinámico multi-sucursal):**
   - `id` (PK auto-increment)
   - `rfc` (`varchar(30)`, indexado, normalizado)
   - `id_global` (`unsignedInteger`, indexado)
   - `branch_code` (`varchar(50)`, código de sucursal activa)
   - `saldo` (`decimal(15, 2)`, default `0`)
   - `existe_en_sucursal` (`boolean`, default `false` — distingue `$0.00` vs. cliente inexistente en esa sucursal)
   - `synced_at` (`timestamp`, nullable)
   - Índice único `(rfc, branch_code)`
   - *Beneficio:* Agregar nuevas sucursales en **Configuración → Conexiones** las incorpora automáticamente como columnas en la vista y en la suma total sin nuevas migraciones.
2. **Tabla `clientes_saldos_cursores` (puntero por sucursal para el trigger `cambios`):**
   - `branch_code` (PK / unique)
   - `ultimo_cambio_id` (`unsignedBigInteger`, default `0`)
   - `ultimo_check_at` (`timestamp`, nullable)
   - `ultimo_error` (`text`, nullable)

### 3.2 Sincronización masiva inicial / bajo demanda (`unidata:sync-clientes-saldos`)
- Comando Artisan ejecutado en segundo plano vía `BackgroundProcess::artisan(...)` con JSON de avance (`storage/app/sync_clientes_saldos_status.json`), igual que `SyncClientesMaestro`:
  1. Toma como universo base todos los clientes de `db_master.clientes_maestro`.
  2. Recorre dinámicamente todas las sucursales activas (`Branch::active()`).
  3. Lee `IdGlobal`, `RFC` y `Saldo_Actual` de `clientes` en cada sucursal conectada y empata por `IdGlobal > 0` con respaldo por `RFC` normalizado (mayúsculas, sin espacios ni guiones).
  4. Actualiza `clientes_saldos_sucursal` y recalcula la suma total en `clientes_maestro.saldo_actual`.
  5. Si una sucursal no responde, registra el error de esa sucursal sin detener las demás y conservando su último saldo conocido.

### 3.3 Watcher automático de cambios de saldo (`unidata:watch-clientes-saldos`)
- Detecta nuevos registros en la tabla `cambios` de cada sucursal activa que tenga dicha tabla (verificado dinámicamente con `hasTable('cambios')`).
- Para cada `clave_registro` (`clientes.Cliente`) detectado con `Saldo_Actual`:
  1. Resuelve `IdGlobal` y `RFC` en la sucursal origen y localiza el registro en `clientes_maestro`.
  2. Consulta el `Saldo_Actual` actualizado en **todas las sucursales activas** con conexión.
  3. Actualiza `clientes_saldos_sucursal` (por sucursal) y `clientes_maestro.saldo_actual` (suma total).
  4. Envía **un solo `POST /customers`** a PowerSales con `BranchId = 99` y `AccountBalance = suma total`.
- Flags de seguridad y pruebas:
  - `--dry-run`: simula la lectura, suma y payload sin mover cursores ni enviar POST a PowerSales.
  - `--once`: ejecuta un solo ciclo y termina (ideal para pruebas controladas o Task Scheduler).
  - `--branch=CODE` / `--id=N`: probar un cambio puntual de `cambios`.
  - Variables en `.env`: `SALDOS_WATCHER_DRY_RUN=true|false` y `POWERSALES_SYNC=true|false`.

### 3.4 Actualización de PowerSales (`BranchId = 99` + Saldo Acumulado)
- **`PowerSalesService.php`:**
  - Cambiar `BranchId` por defecto de `9` a **`99`** en `clienteAutoRules()` y en `syncCliente()`.
- **`ClientesController.php` (`store` y `update`) y `ClientesHomologacionController.php` (`enviarPowerSales`):**
  - En lugar de leer únicamente el saldo de `AIESA`, sumar el `Saldo_Actual` de todas las sucursales activas (actualizando `clientes_saldos_sucursal` y `clientes_maestro.saldo_actual`) y enviar ese saldo acumulado con `BranchId = 99`.

### 3.5 Módulo Web `/clientes/saldos` (`ClientesSaldosController` + `clientes/saldos.blade.php`)
- **Rutas:**
  - `GET /clientes/saldos` (`clientes.saldos`): tabla paginada desde `clientes_maestro` cruzada con `clientes_saldos_sucursal`.
  - `POST /clientes/saldos/sync`: dispara `unidata:sync-clientes-saldos` en segundo plano.
  - `GET /clientes/saldos/sync/status`: polling del progreso.
  - `GET /clientes/saldos/export`: exportación CSV/Excel con filtros activos.
- **Vista (`resources/views/clientes/saldos.blade.php`):**
  - Botón **Sincronizar Saldos** con barra de progreso y fecha de última sincronización.
  - Tarjetas resumen: **Saldo Total Global** y subtotal por cada sucursal activa.
  - Buscador por `IDGlobal`, `RFC` o `Razón Social` + filtro **Solo con saldo > 0** + ordenamiento por columnas.
  - Columnas de la tabla: `IDGlobal` | `RFC` | `Razón Social` | *[una columna dinámica por cada sucursal activa]* | **`Saldo Total`**.

---

## 4. Plan de Pruebas y Despliegue Seguro (4 Fases)

1. **Fase 1 — Solo lectura (`--dry-run`):**
   - Correr `php artisan unidata:watch-clientes-saldos --dry-run --once` contra `aiesa_qa` usando registros reales ya existentes en `cambios`.
   - Validar en consola/log: detección del cliente, saldos leídos en cada sucursal, suma total exacta y JSON del payload con `BranchId: 99` y `AccountBalance: <suma>`. **Cero escrituras y cero impacto en Proteo.**
2. **Fase 2 — Carga inicial en QA:**
   - Ejecutar **Sincronizar Saldos** desde `/clientes/saldos` en QA y validar que todos los clientes de **Lista de Clientes** aparezcan con su saldo por sucursal y suma total correcta.
3. **Fase 3 — Prueba controlada de trigger en QA:**
   - Modificar el `Saldo_Actual` de un cliente de prueba en QA (o insertar un registro en `aiesa_qa.cambios`) y correr el watcher con `--once`.
   - Verificar:
     - `powersales_sync_logs` en Unidata registra `POST /customers` con `BranchId = 99` y saldo acumulado.
     - `/clientes/saldos` refleja inmediatamente el nuevo saldo y total.
     - Proteo sigue procesando `articuloalm` y `surtidopedido` sin ningún error ni bloqueo.
4. **Fase 4 — Corte en Producción:**
   - En Proteo: quitar `'clientes'` de `tablas_activas` para detener los POST individuales con `BranchId = 9`.
   - En Unidata: inicializar el puntero `ultimo_cambio_id` al `MAX(id)` actual de `cambios` en cada sucursal (para no reprocesar histórico viejo) y activar el watcher en modo real (`SALDOS_WATCHER_DRY_RUN=false`).
