# Comandos Importantes — Sistema Unidata

Guía rápida de comandos Artisan y mantenimiento para ejecutar desde la raíz del proyecto (`C:\xampp\htdocs\Unidata`).

---

## Checklist de esta Actualización (Saldos Clientes + PowerSales BranchId 99 — 2026-12-30)

Ejecuta estos comandos **en orden** al bajar o desplegar esta actualización:

```powershell
# 1. Aplicar migraciones nuevas (crea clientes_saldos_sucursal y clientes_saldos_cursores)
php artisan migrate --force

# 2. Limpiar caché de configuración, rutas y vistas
php artisan optimize:clear

# 3. Verificar que las 4 rutas del módulo Saldos Clientes quedaron registradas
php artisan route:list --path=clientes/saldos

# 4. Cargar por primera vez los saldos de todas las sucursales activas
#    (también puedes hacerlo desde la web en /clientes/saldos -> "Sincronizar Saldos")
php artisan unidata:sync-clientes-saldos

# 5. Probar el watcher en modo simulación (NO escribe en BD ni manda POST a PowerSales)
php artisan unidata:watch-clientes-saldos --dry-run --once
```

### Cuando ya vayas a encender el envío automático real (corte con Proteo):
1. En **Proteo**, desactivar `'clientes'` de `tablas_activas` (para que Proteo deje de mandar `POST /customers` con `BranchId = 9`).
2. Confirmar en `.env` de Unidata:
   ```ini
   POWERSALES_SYNC=true
   PS_CLIENTE_BRANCH_ID=99
   SALDOS_WATCHER_DRY_RUN=false
   ```
3. Inicializar el puntero al último ID actual de `cambios` (para no reprocesar histórico viejo) y arrancar el watcher:
   ```powershell
   php artisan unidata:watch-clientes-saldos --init-cursors
   php artisan unidata:watch-clientes-saldos --interval=5
   ```

---

## 1. Saldos Clientes y Watcher hacia PowerSales (`BranchId = 99`)

### Sincronización masiva inicial (todos los clientes del maestro)
Lee el `Saldo_Actual` de todas las sucursales activas, llena `clientes_saldos_sucursal` y actualiza la suma en `clientes_maestro.saldo_actual`:
```powershell
php artisan unidata:sync-clientes-saldos
```

### Pruebas del Watcher en modo simulación (`--dry-run`)
No modifica BD, no mueve cursores ni envía POST real a PowerSales:
```powershell
# Simular los últimos cambios de Saldo_Actual en sucursales con tabla `cambios`
php artisan unidata:watch-clientes-saldos --dry-run --once

# Simular un ID específico de la tabla `cambios` en una sucursal
php artisan unidata:watch-clientes-saldos --dry-run --once --branch=AIESA --id=36382
```

### Inicializar cursores antes de encender en QA / Producción
Fija `ultimo_cambio_id = MAX(id)` en cada sucursal con tabla `cambios` para evitar reprocesar registros históricos viejos:
```powershell
php artisan unidata:watch-clientes-saldos --init-cursors
```

### Ejecutar el Watcher en modo real
Detecta cambios de `Saldo_Actual` en `cambios` (solo lectura, sin tocar Proteo), recalcula la suma en todas las sucursales activas y manda un solo `POST /customers` con `BranchId = 99`:
```powershell
# Un solo ciclo (útil para pruebas o Programador de Tareas de Windows)
php artisan unidata:watch-clientes-saldos --once

# Modo continuo cada 5 segundos
php artisan unidata:watch-clientes-saldos --interval=5
```

### Variables `.env` relacionadas
```ini
POWERSALES_SYNC=true          # false apaga todos los POST hacia PowerSales
PS_CLIENTE_BRANCH_ID=99       # BranchId consolidado para /customers (default 99)
SALDOS_WATCHER_DRY_RUN=false  # true fuerza simulación global en el watcher
```

---

## 2. Clientes

```powershell
# Homologación masiva de clientes desde sucursales activas hacia clientes_maestro
php artisan unidata:sync-clientes-maestro
```

---

## 3. Artículos, Homologación y DB Master

```powershell
# Sincronizar Matriz de Homologación desde todas las sucursales activas
php artisan unidata:sync-matriz

# Sincronizar Matriz Maestra hacia db_master.Articulos
php artisan unidata:sync-dbmaster

# Ejecutar una carga masiva CSV específica por ID de csv_historial (normalmente corre en fondo)
php artisan unidata:carga-masiva <HISTORIAL_ID>

# Ejecutar una exportación Excel pesada en segundo plano
php artisan unidata:export-bg <MODULO> <JOB_ID>
```

---

## 4. Sucursales y Conexiones

```powershell
# Ver listado y estado de conexión de todas las sucursales activas
php artisan branches:status

# Probar la conexión a una sucursal específica (por código o ID)
php artisan branches:test AIESA
php artisan branches:test DEASA
```

---

## 5. Base de Datos, Migraciones y Caché

```powershell
# Aplicar migraciones pendientes (producción / QA)
php artisan migrate --force

# Ver estado de migraciones
php artisan migrate:status

# Limpiar todas las cachés (config, rutas, vistas, app) tras cambiar .env o actualizar código
php artisan optimize:clear

# Compilar cachés para rendimiento en producción
php artisan config:cache
php artisan route:cache
php artisan view:cache

# Verificar rutas de un módulo específico
php artisan route:list --path=clientes/saldos
```

---

## 6. Revisión Rápida de Logs (PowerShell)

```powershell
# Log del watcher automático de saldos de clientes
Get-Content storage\logs\saldos_clientes_watcher.log -Tail 50

# Log de sincronización masiva de saldos en segundo plano
Get-Content storage\logs\sync_clientes_saldos_bg.log -Tail 50

# Log de envíos a PowerSales
Get-Content storage\logs\powersales.log -Tail 50

# Log de homologación de clientes
Get-Content storage\logs\homologacion_clientes.log -Tail 50

# Log general de Laravel
Get-Content storage\logs\laravel.log -Tail 80
```
