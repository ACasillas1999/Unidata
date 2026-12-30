<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Envia altas/ediciones de articulos y clientes a PowerSales,
 * armando el payload segun el mapeo de campos guardado en proteo_db.field_mapping.
 */
class PowerSalesService
{
    protected function baseUrl(): string
    {
        return rtrim((string) config('services.powersales.base_url'), '/');
    }

    protected function token(): string
    {
        return (string) config('services.powersales.token');
    }

    protected function logger()
    {
        return Log::build([
            'driver' => 'single',
            'path'   => storage_path('logs/powersales.log'),
        ]);
    }

    /**
     * Filas crudas de field_mapping para una entidad (ps_field/erp_column/fixed_value).
     */
    public function mappingRows(string $entity): \Illuminate\Support\Collection
    {
        return DB::connection('proteo_db')
            ->table('field_mapping')
            ->where('entity', $entity)
            ->orderBy('ps_field')
            ->get();
    }

    /**
     * Igual que mappingRows() pero agrupado en las 4 categorias visuales de Proteo:
     * los campos "PL_*" de entity=articulo son su propia categoria (Listas de Precios),
     * aunque en la tabla comparten `entity=articulo` con los campos de producto.
     */
    public function mappingGroups(): array
    {
        $groups = [
            'articulo'     => ['label' => 'Artículos (productos)',       'rows' => collect()],
            'pricelist'    => ['label' => 'Listas de Precios',           'rows' => collect()],
            'discountlist' => ['label' => 'Listas de Descuentos',        'rows' => collect()],
            'articuloalm'  => ['label' => 'Inventario (articuloalm)',    'rows' => collect()],
            'cliente'      => ['label' => 'Clientes (customers)',        'rows' => collect()],
        ];

        foreach ($this->mappingRows('articulo') as $row) {
            $groups[$this->isPriceListField($row->ps_field) ? 'pricelist' : 'articulo']['rows']->push($row);
        }
        $groups['articuloalm']['rows'] = $this->mappingRows('articuloalm');
        $groups['cliente']['rows']     = $this->mappingRows('cliente');

        // Campos "automaticos" que Proteo calcula por logica propia y por eso NUNCA
        // viven en field_mapping (ni siquiera aparecen como fila). Se agregan aqui
        // solo para que la vista de mapeo no los muestre como "sin mapear".
        foreach ($this->articuloAutoRules() as $auto) {
            $groups['articulo']['rows']->push($auto);
        }

        foreach ($this->discountListAutoRules() as $auto) {
            $groups['discountlist']['rows']->push($auto);
        }

        // Las reglas automaticas reemplazan la fila de BD con el mismo ps_field
        // (ej. IsEarlyOrderEnabled existe en field_mapping pero sin columna ERP).
        $clienteAuto = $this->clienteAutoRules();
        $autoFields  = array_map(fn ($a) => $a->ps_field, $clienteAuto);
        $groups['cliente']['rows'] = $groups['cliente']['rows']
            ->reject(fn ($r) => in_array($r->ps_field, $autoFields, true)
                && empty($r->erp_column) && ($r->fixed_value === null || $r->fixed_value === ''))
            ->values();
        foreach ($clienteAuto as $auto) {
            $groups['cliente']['rows']->push($auto);
        }

        return $groups;
    }

    protected function isPriceListField(string $psField): bool
    {
        return str_starts_with($psField, 'PL_');
    }

    /**
     * Filas sinteticas (no vienen de la BD) que describen campos con logica automatica
     * hardcodeada en Proteo. Usadas para mostrar en /powersales/mapeo y para calcular
     * el valor real en buildArticuloPayload().
     */
    protected function articuloAutoRules(): array
    {
        return [
            (object) [
                'ps_field'    => 'BrandId',
                'erp_column'  => null,
                'fixed_value' => null,
                'auto_note'   => 'Automático — primeros 5 caracteres del SKU',
            ],
        ];
    }

    protected function clienteAutoRules(): array
    {
        return [
            (object) [
                'ps_field'    => 'PriceListNumber',
                'erp_column'  => null,
                'fixed_value' => 'Precio_Especial',
                'auto_note'   => 'Fijo — Siempre lista Id 3 "Precio_Especial" (PriceListId = 3)',
            ],
            (object) [
                'ps_field'    => 'PriceListId',
                'erp_column'  => null,
                'fixed_value' => '3',
                'auto_note'   => 'Fijo — Siempre 3 (Precio_Especial en /pricelists)',
            ],
            (object) [
                'ps_field'    => 'BranchId',
                'erp_column'  => null,
                'fixed_value' => (string) config('services.powersales.cliente_branch_id', 99),
                'auto_note'   => 'Automático — Consolidado Unidata (99: saldo acumulado de todas las sucursales)',
            ],
            (object) [
                'ps_field'    => 'CallDay / DayOffSet / DefaultPaymentTypeId',
                'erp_column'  => 'Dias_Credito',
                'fixed_value' => '0 / 1',
                'auto_note'   => 'Automático — Valores enteros por defecto para evitar restricciones no-null en PowerSales',
            ],
            (object) [
                'ps_field'    => 'AccountBalance',
                'erp_column'  => 'Saldo_Actual',
                'fixed_value' => '0',
                'auto_note'   => 'Automático — Saldo acumulado del cliente (suma de todas las sucursales activas)',
            ],
            (object) [
                'ps_field'    => 'CreditLimit',
                'erp_column'  => 'Limite_Credito',
                'fixed_value' => '0',
                'auto_note'   => 'Automático — Límite de crédito del cliente (por defecto 0)',
            ],
            (object) [
                'ps_field'    => 'IsEarlyOrderEnabled',
                'erp_column'  => 'IdOpcionBloqueo',
                'fixed_value' => null,
                'auto_note'   => 'Automático — Toma el valor de IdOpcionBloqueo del cliente (por defecto 0)',
            ],
            (object) [
                'ps_field'    => 'IsCreatedOrderEnabled',
                'erp_column'  => 'IdOpcionBloqueo',
                'fixed_value' => null,
                'auto_note'   => 'Automático — Toma el valor de IdOpcionBloqueo del cliente (por defecto 0)',
            ],
            (object) [
                'ps_field'    => 'CustomerClassificationId',
                'erp_column'  => 'Clasificacion',
                'fixed_value' => '1',
                'auto_note'   => 'Automático — Columna Clasificacion; por defecto 1 (TIENDA) si es 0 o vacío',
            ],
            (object) [
                'ps_field'    => 'IsCredit',
                'erp_column'  => 'Condicion_Pago',
                'fixed_value' => null,
                'auto_note'   => 'Automático — 1 si Condicion_Pago es CRE, 0 si CONT (respaldo: OtorgoCredito)',
            ],
            (object) [
                'ps_field'    => 'CreditDays',
                'erp_column'  => 'Dias_Credito',
                'fixed_value' => null,
                'auto_note'   => 'Automático — Toma los días de crédito del cliente (Dias_Credito)',
            ],
            (object) [
                'ps_field'    => 'TaxRegimeCatalogId',
                'erp_column'  => 'RegimenFiscal',
                'fixed_value' => null,
                'auto_note'   => 'Automático — Toma el régimen fiscal del cliente (ej: 624)',
            ],
            (object) [
                'ps_field'    => 'Address1',
                'erp_column'  => 'Calle, Exterior, Interior, Colonia, Cod_Postal',
                'fixed_value' => null,
                'auto_note'   => 'Automático — Concatena Calle, Núm. Exterior/Interior, Colonia y CP para PowerSales',
            ],
            (object) [
                'ps_field'    => 'InvoiceAddress',
                'erp_column'  => 'Cod_Postal',
                'fixed_value' => null,
                'auto_note'   => 'Automático — Envía únicamente el Código Postal (Cod_Postal)',
            ],
            (object) [
                'ps_field'    => 'CityId / StateId',
                'erp_column'  => 'Ciudad, Municipio, Estado',
                'fixed_value' => null,
                'auto_note'   => 'Automático — Mapea el ID único de Ciudad y Estado desde la homologación geográfica de PowerSales',
            ],
        ];
    }

    protected function discountListAutoRules(): array
    {
        return [
            (object) [
                'ps_field'    => 'DiscountList 1 (Desc_Precio_Venta)',
                'erp_column'  => 'des_precio_venta',
                'fixed_value' => null,
                'auto_note'   => 'Columna ERP: des_precio_venta (% Desc. Venta)',
            ],
            (object) [
                'ps_field'    => 'DiscountList 2 (Desc_Precio_Espec)',
                'erp_column'  => 'desc_precio_espec',
                'fixed_value' => null,
                'auto_note'   => 'Columna ERP: desc_precio_espec (% Desc. Especial)',
            ],
            (object) [
                'ps_field'    => 'DiscountList 3 (Desc_Precio4)',
                'erp_column'  => 'desc_precio4',
                'fixed_value' => null,
                'auto_note'   => 'Columna ERP: desc_precio4 (% Desc. 4)',
            ],
            (object) [
                'ps_field'    => 'DiscountList 4 (Descuento Gerente)',
                'erp_column'  => 'desc_proveedor',
                'fixed_value' => null,
                'auto_note'   => 'Columna ERP: desc_proveedor, enviado AJUSTADO: 100 − ((100 − desc_proveedor) / 97) × 100 (Precio Gerente lista cambiada)',
            ],
            (object) [
                'ps_field'    => 'DiscountList 5 (Descuento Pricing)',
                'erp_column'  => 'porcetaje_descuento',
                'fixed_value' => null,
                'auto_note'   => 'Columna ERP: porcetaje_descuento (% Descuento)',
            ],
            (object) [
                'ps_field'    => 'DiscountList 6 (Descuento Encargado Pricing)',
                'erp_column'  => null,
                'fixed_value' => '100',
                'auto_note'   => 'Fijo: 100 (Hardcodeado)',
            ],
        ];
    }

    /**
     * Arma el payload PowerSales a partir de datos en formato sucursal (PascalCase)
     * usando field_mapping. $source debe tener las llaves tal como existen en la
     * tabla `articulo`/`clientes` de sucursal (ej. Clave_Articulo, RFC, Razon_Social).
     * $psFieldFilter opcional: solo incluye filas cuyo ps_field pase el filtro.
     */
    protected function buildPayload(string $entity, array $source, ?callable $psFieldFilter = null): array
    {
        $payload = [];
        foreach ($this->mappingRows($entity) as $row) {
            if ($psFieldFilter !== null && !$psFieldFilter($row->ps_field)) {
                continue;
            }
            if ($row->erp_column !== null && $row->erp_column !== '' && array_key_exists($row->erp_column, $source)) {
                $payload[$row->ps_field] = $source[$row->erp_column];
            } elseif ($row->fixed_value !== null && $row->fixed_value !== '') {
                $payload[$row->ps_field] = $row->fixed_value;
            } else {
                $payload[$row->ps_field] = '';
            }
        }

        return $payload;
    }

    /**
     * Payload de producto (entity=articulo, excluyendo PL_*) a partir de datos formato sucursal.
     * Publico para reutilizar en exportaciones (ej. DBMasterController).
     */
    public function buildArticuloPayload(array $branchData): array
    {
        $payload = $this->buildPayload('articulo', $branchData, fn ($f) => !$this->isPriceListField($f));

        // BrandId es requerido en PowerSales pero no vive en field_mapping (regla
        // automatica de Proteo: primeros 5 caracteres del SKU). Sin esto, PowerSales
        // lo defaultea a 0 y el producto no aparece filtrado por marca.
        $sku = $branchData['Clave_Articulo'] ?? null;
        if ($sku !== null && $sku !== '') {
            $payload['BrandId'] = mb_substr((string) $sku, 0, 5);
        }

        // AU-03 / ED-13: no enviar campos sin dato. PowerSales convierte "" en NULL y la
        // tabla `products` rechaza NULL (IsDecimal, IsPMRequired...). Omitidos, PowerSales
        // usa su valor por defecto, como funcionaba antes del commit 3a060e4 (oct-2026).
        $payload = array_filter($payload, fn ($v) => $v !== '' && $v !== null);

        return $payload;
    }

    /**
     * Payload de lista de precios (entity=articulo, solo PL_*) a partir de datos formato sucursal.
     * Publico para reutilizar en exportaciones (ej. DBMasterController).
     */
    public function buildPriceListPayload(array $branchData): array
    {
        return $this->buildPayload('articulo', $branchData, fn ($f) => $this->isPriceListField($f));
    }

    /**
     * Payload de inventario (entity=articuloalm) a partir de una fila de la tabla `articuloalm`
     * de sucursal (ya viene en PascalCase real, ej. Clave_Articulo, Almacen, Existencia_Fisica).
     * Publico para reutilizar en exportaciones (ej. InventarioController).
     */
    public function buildInventarioPayload(array $source): array
    {
        return $this->buildPayload('articuloalm', $source);
    }

    public const MSG_DESACTIVADO = 'Envío desactivado (POWERSALES_SYNC=false)';

    /** Paso 0: interruptor para probar en QA sin mandar nada a PowerSales (config/services.php). */
    protected function envioHabilitado(): bool
    {
        return filter_var(config('services.powersales.sync_enabled', true), FILTER_VALIDATE_BOOLEAN);
    }

    protected function post(string $entity, string $endpoint, array $payload, string $refLabel): array
    {
        $logger = $this->logger();

        try {
            if (empty($payload)) {
                $logger->warning("PowerSales {$endpoint} [{$refLabel}]: payload vacio, no se envia (revisar field_mapping).");
                $this->saveAudit($entity, $endpoint, $refLabel, $payload, false, null, 'Payload vacio (revisar field_mapping).');
                return [
                    'success' => false,
                    'status'  => null,
                    'message' => 'Payload vacío (revisar field_mapping)',
                ];
            }

            if (!$this->envioHabilitado()) {
                $logger->info("PowerSales {$endpoint} [{$refLabel}] NO enviado (POWERSALES_SYNC=false): " . json_encode($payload));
                $this->saveAudit($entity, $endpoint, $refLabel, $payload, false, null, self::MSG_DESACTIVADO);
                return [
                    'success' => false,
                    'status'  => null,
                    'message' => self::MSG_DESACTIVADO,
                ];
            }

            $logger->info("PowerSales {$endpoint} [{$refLabel}] payload enviado: " . json_encode($payload));

            $response = Http::withToken($this->token())
                ->timeout(15)
                ->post($this->baseUrl() . $endpoint, ['data' => [$payload]]);

            $body = $response->body();
            $json = json_decode($body, true);

            $isSuccess = $response->successful();
            $message = 'Sincronizado correctamente a PowerSales';
            if ($isSuccess && !is_array($json) && trim($body) !== '') {
                // AU-03: PowerSales responde HTTP 200 con el error SQL como texto
                // ("SQLSTATE[23000]: ..."); eso no es un éxito.
                $isSuccess = false;
                $message = 'Respuesta inesperada de PowerSales: ' . mb_substr(is_string($json) ? $json : $body, 0, 200);
            } elseif ($isSuccess && is_array($json)) {
                if (!empty($json['error']) && $json['error'] != 0) {
                    $isSuccess = false;
                    $message = $json['message'] ?? 'Error reportado por API de PowerSales';
                } elseif (isset($json['ok']) && $json['ok'] == 0 && !empty($json['noInsert'])) {
                    $isSuccess = false;
                    $message = 'Registro no insertado en PowerSales';
                }
            } elseif (!$isSuccess) {
                $message = "Error HTTP {$response->status()} en PowerSales";
            }

            if ($isSuccess) {
                $logger->info("PowerSales {$endpoint} [{$refLabel}] OK. Body: " . $body);
            } else {
                $logger->error("PowerSales {$endpoint} [{$refLabel}] FALLO {$response->status()}: " . $body);
            }

            $this->saveAudit($entity, $endpoint, $refLabel, $payload, $isSuccess, $response->status(), $body);

            return [
                'success' => $isSuccess,
                'status'  => $response->status(),
                'message' => $message,
                'body'    => $body,
            ];
        } catch (Throwable $e) {
            $err = $this->cleanUtf8($e->getMessage());
            $logger->error("PowerSales {$endpoint} [{$refLabel}] EXCEPCION: " . $err);
            $this->saveAudit($entity, $endpoint, $refLabel, $payload, false, null, 'EXCEPCION DE CONEXION/CODIGO: ' . $err);

            return [
                'success' => false,
                'status'  => null,
                'message' => 'Excepción de conexión: ' . $err,
            ];
        }
    }

    /**
     * Igual que post() pero para endpoints que reciben varias filas en un solo POST
     * (ej. /pricelists, /pricelistsdetails), donde $rows ya viene armado como lista de dicts.
     */
    protected function postBatch(string $entity, string $endpoint, array $rows, string $refLabel): void
    {
        $logger = $this->logger();

        try {
            if (empty($rows)) {
                $logger->warning("PowerSales {$endpoint} [{$refLabel}]: sin filas, no se envia.");
                $this->saveAudit($entity, $endpoint, $refLabel, [], false, null, 'Sin filas para enviar.');
                return;
            }

            if (!$this->envioHabilitado()) {
                $logger->info("PowerSales {$endpoint} [{$refLabel}] NO enviado (POWERSALES_SYNC=false): " . json_encode($rows));
                $this->saveAudit($entity, $endpoint, $refLabel, $rows, false, null, self::MSG_DESACTIVADO);
                return;
            }

            $logger->info("PowerSales {$endpoint} [{$refLabel}] payload enviado: " . json_encode($rows));

            $response = Http::withToken($this->token())
                ->timeout(15)
                ->post($this->baseUrl() . $endpoint, ['data' => $rows]);

            $body = $response->body();
            $json = json_decode($body, true);

            $isSuccess = $response->successful();
            if ($isSuccess && is_array($json)) {
                if (!empty($json['error']) && $json['error'] != 0) {
                    $isSuccess = false;
                } elseif (isset($json['ok']) && $json['ok'] == 0 && !empty($json['noInsert'])) {
                    $isSuccess = false;
                }
            }

            if ($isSuccess) {
                $logger->info("PowerSales {$endpoint} [{$refLabel}] OK. Body: " . $body);
            } else {
                $logger->error("PowerSales {$endpoint} [{$refLabel}] FALLO {$response->status()}: " . $body);
            }

            $this->saveAudit($entity, $endpoint, $refLabel, $rows, $isSuccess, $response->status(), $body);
        } catch (Throwable $e) {
            $logger->error("PowerSales {$endpoint} [{$refLabel}] EXCEPCION: " . $e->getMessage());
            $this->saveAudit($entity, $endpoint, $refLabel, $rows, false, null, 'EXCEPCION DE CONEXION/CODIGO: ' . $e->getMessage());
        }
    }

    /**
     * Guarda un registro de auditoria en powersales_sync_logs para poder revisarlo desde la UI.
     * Nunca lanza excepciones (mismo criterio que el resto del servicio).
     */
    protected function saveAudit(string $entity, string $endpoint, string $refLabel, array $payload, bool $success, ?int $statusCode, ?string $responseBody): void
    {
        try {
            $cleanResponseBody = $responseBody !== null ? mb_substr($this->cleanUtf8($responseBody), 0, 60000) : null;

            DB::connection('mysql')->table('powersales_sync_logs')->insert([
                'entity'        => $entity,
                'endpoint'      => $endpoint,
                'referencia'    => $refLabel,
                'payload'       => json_encode($this->cleanUtf8($payload), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                'success'       => $success,
                'status_code'   => $statusCode,
                'response_body' => $cleanResponseBody,
                'created_at'    => now(),
            ]);
        } catch (Throwable $e) {
            $this->logger()->error("No se pudo guardar auditoria PowerSales: " . $this->cleanUtf8($e->getMessage()));
        }
    }

    /**
     * $branchData: array en formato sucursal (PascalCase), ej. Clave_Articulo, Descripcion, Costo_Promedio...
     * No lanza excepciones: cualquier fallo (mapeo, red, API) se loguea en storage/logs/powersales.log.
     */
    public function syncArticulo(array $branchData): void
    {
        $ref = $branchData['Clave_Articulo'] ?? 'sin-clave';
        try {
            $payload = $this->buildArticuloPayload($branchData);
        } catch (Throwable $e) {
            $this->logger()->error("PowerSales /products [{$ref}] EXCEPCION armando payload: " . $e->getMessage());
            $this->saveAudit('articulo', '/products', (string) $ref, [], false, null, 'EXCEPCION armando payload: ' . $e->getMessage());
            return;
        }
        $this->post('articulo', '/products', $payload, (string) $ref);
    }

    /**
     * Headers de las 4 listas de precio que PowerSales espera en /pricelists.
     * Nombres fijos (no vienen de field_mapping): Precio_Lista, Precio_Venta, Precio_Especial, Precio4.
     */
    protected function priceListDefinitions(): array
    {
        return [
            ['Name' => 'Precio_Lista',    'IsActive' => 1, 'IsDefault' => 0, 'PriceListNumber' => 'Precio_Lista'],
            ['Name' => 'Precio_Venta',    'IsActive' => 1, 'IsDefault' => 0, 'PriceListNumber' => 'Precio_Venta'],
            ['Name' => 'Precio_Especial', 'IsActive' => 1, 'IsDefault' => 0, 'PriceListNumber' => 'Precio_Especial'],
            ['Name' => 'Precio4',         'IsActive' => 1, 'IsDefault' => 0, 'PriceListNumber' => 'Precio4'],
        ];
    }

    /**
     * Registra las 4 listas de precio en PowerSales (POST /pricelists). Se cachea 1 dia
     * para no re-enviar en cada alta/edicion de articulo (los headers casi nunca cambian).
     * No lanza excepciones.
     */
    public function syncPriceListHeaders(): void
    {
        // Las listas de precios ya están creadas en PowerSales; no es necesario enviar encabezados.
        return;
    }

    /**
     * Envia a /pricelistsdetails el precio de este articulo en cada lista mapeada (PL_*).
     * $branchData: array en formato sucursal (PascalCase), ej. Clave_Articulo, Precio_Lista...
     * Cost sale siempre de Costo_Ult_Compra (misma columna para las 4 listas, no configurable).
     * No lanza excepciones.
     */
    public function syncArticuloPriceListDetails(array $branchData): void
    {
        $sku = $branchData['Clave_Articulo'] ?? null;
        if ($sku === null || $sku === '') {
            return;
        }

        try {
            $cost = $branchData['Costo_Ult_Compra'] ?? null;
            $mnUsd = strtoupper(trim((string) ($branchData['MN_USD'] ?? $branchData['mn_usd'] ?? 'M')));
            $currency = in_array($mnUsd, ['U', '1', 'USD'], true) ? 'USD' : 'MXN';

            $rows = [];
            foreach ($this->mappingRows('articulo') as $row) {
                if (!$this->isPriceListField($row->ps_field)) {
                    continue;
                }
                if ($row->erp_column === null || $row->erp_column === '' || !array_key_exists($row->erp_column, $branchData)) {
                    continue;
                }
                $price = $branchData[$row->erp_column];
                if ($price === null || $price === '') {
                    continue;
                }

                $rows[] = [
                    'ProductId'   => $sku,
                    'PriceListId' => substr($row->ps_field, 3), // quita el prefijo "PL_"
                    'Cost'        => $cost,
                    'Price'       => $price,
                    'Currency'    => $currency,
                    'IsActive'    => 1,
                ];
            }
        } catch (Throwable $e) {
            $this->logger()->error("PowerSales /pricelistsdetails [{$sku}] EXCEPCION armando payload: " . $e->getMessage());
            $this->saveAudit('pricelist', '/pricelistsdetails', (string) $sku, [], false, null, 'EXCEPCION armando payload: ' . $e->getMessage());
            return;
        }

        $this->postBatch('pricelist', '/pricelistsdetails', $rows, (string) $sku);
    }

    /**
     * Headers de las 6 listas de descuento que PowerSales espera en /discountlist.
     */
    protected function discountListDefinitions(): array
    {
        return [
            ['DiscountListId' => 1, 'DiscountListNumber' => '1', 'Name' => 'Desc_Precio_Venta',           'Description' => 'Descuento Precio Venta',          'IsActive' => 1, 'CreatedBy' => 1],
            ['DiscountListId' => 2, 'DiscountListNumber' => '2', 'Name' => 'Desc_Precio_Espec',           'Description' => 'Descuento Precio Especial',       'IsActive' => 1, 'CreatedBy' => 1],
            ['DiscountListId' => 3, 'DiscountListNumber' => '3', 'Name' => 'Desc_Precio4',                'Description' => 'Descuento Precio 4',              'IsActive' => 1, 'CreatedBy' => 1],
            ['DiscountListId' => 4, 'DiscountListNumber' => '4', 'Name' => 'Descuento Gerente',           'Description' => 'Descuento Gerente',               'IsActive' => 1, 'CreatedBy' => 1],
            ['DiscountListId' => 5, 'DiscountListNumber' => '5', 'Name' => 'Descuento Pricing',           'Description' => 'Descuento Pricing',               'IsActive' => 1, 'CreatedBy' => 1],
            ['DiscountListId' => 6, 'DiscountListNumber' => '6', 'Name' => 'Descuento Encargado Pricing', 'Description' => 'Descuento Encargado Pricing',     'IsActive' => 1, 'CreatedBy' => 1],
        ];
    }

    /**
     * Registra las 6 listas de descuento en PowerSales (POST /discountlist). Se cachea 1 dia.
     */
    public function syncDiscountListHeaders(): void
    {
        // Las listas de descuentos ya están creadas en PowerSales; no es necesario enviar encabezados.
        return;
    }

    /**
     * Envia a /discountlistdetail los 6 descuentos de este articulo.
     */
    public function syncArticuloDiscountListDetails(array $branchData): void
    {
        $sku = $branchData['Clave_Articulo'] ?? $branchData['clave'] ?? null;
        if ($sku === null || $sku === '') {
            return;
        }

        try {
            $now = now()->format('Y-m-d H:i:s');

            $getVal = function ($pascalKey, $snakeKey, $default = '0') use ($branchData) {
                if (isset($branchData[$pascalKey]) && $branchData[$pascalKey] !== null && $branchData[$pascalKey] !== '') {
                    return (string) $branchData[$pascalKey];
                }
                if (isset($branchData[$snakeKey]) && $branchData[$snakeKey] !== null && $branchData[$snakeKey] !== '') {
                    return (string) $branchData[$snakeKey];
                }
                return (string) $default;
            };

            // Lista 4 (Descuento Gerente): PowerSales usa el "Precio Gerente (lista cambiada)", no el de Magic.
            // Desc. ajustado = 100 - ((100 - Desc_Proveedor) / 97) * 100  => P.Lista * (100 - Desc_Proveedor) / 97.
            // Magic/maestro siguen guardando Desc_Proveedor original. Con Desc_Proveedor < 3 sale negativo y se manda así (decisión del usuario).
            $descProveedor = (float) $getVal('Desc_Proveedor', 'desc_proveedor');
            $descGerenteAjustado = 100 - ((100 - $descProveedor) / 97) * 100;

            $discountMap = [
                1 => $getVal('Desc_Precio_Venta', 'des_precio_venta'),
                2 => $getVal('Desc_Precio_Espec', 'desc_precio_espec'),
                3 => $getVal('Desc_Precio4', 'desc_precio4'),
                4 => (string) $descGerenteAjustado,
                5 => $getVal('PorcentajeDescuento', 'porcetaje_descuento'),
                6 => '100',
            ];

            $rows = [];
            foreach ($discountMap as $listId => $discountVal) {
                $valFloat = round((float)$discountVal, 4);
                $discNum  = (string) $listId;
                $rows[] = [
                    'DiscountListId'     => (int) $listId,
                    'DiscountListNumber' => $discNum,
                    'ProductId'          => (string) $sku,
                    'RangeMin'           => 1,
                    'RangeMax'           => 9999,
                    'Discount'           => $valFloat,
                    'DiscountPct'        => $valFloat,
                    'DiscountAppliedTo'  => 1,
                    'Type'               => '%',
                    'IsActive'           => 1,
                    'ExternalReference'  => $discNum,
                    'CreatedBy'          => 1,
                    'CreatedDate'        => $now,
                    'ModifiedBy'         => 1,
                    'ModifiedDate'       => $now,
                ];
            }
        } catch (Throwable $e) {
            $this->logger()->error("PowerSales /discountlistdetail [{$sku}] EXCEPCION armando payload: " . $e->getMessage());
            $this->saveAudit('discountlist', '/discountlistdetail', (string) $sku, [], false, null, 'EXCEPCION armando payload: ' . $e->getMessage());
            return;
        }

        $this->postBatch('discountlist', '/discountlistdetail', $rows, (string) $sku);
    }

    /**
     * Sincroniza la ficha del cliente hacia PowerSales (endpoint /customers).
     * $branchData: array en formato sucursal (PascalCase), ej. RFC, Razon_Social...
     * $branchId (opcional): ID de la sucursal en PowerSales. Por defecto asigna 9 (AIESA).
     *
     * EXPANSION MULTI-SUCURSAL POWERSALES (FUTURO):
     * Para enviar a mas sucursales en el futuro, pasa el BranchId especifico como 2do argumento:
     * $powerSales->syncCliente($branchData, $branchIdEspecifico);
     *
     * No lanza excepciones: cualquier fallo (mapeo, red, API) se loguea en storage/logs/powersales.log.
     */
    public function syncCliente(array $branchData, ?int $branchId = null, bool $dryRun = false): array
    {
        $ref = $branchData['RFC'] ?? 'sin-rfc';
        $defaultBranchId = (int) config('services.powersales.cliente_branch_id', 99);
        $resolvedBranchId = $branchId
            ?? (!empty($branchData['BranchId']) ? (int)$branchData['BranchId'] : $defaultBranchId);

        try {
            $payload = $this->buildPayload('cliente', $branchData);

            // PowerSales solo acepta un único correo principal en su campo Email.
            // Si en Unidata vienen múltiples correos separados por coma, tomar únicamente el primero.
            $rawEmail = $payload['Email'] ?? $branchData['email'] ?? $branchData['e_mail'] ?? '';
            if (!empty($rawEmail)) {
                $emailList = preg_split('/[,;]+/', (string) $rawEmail, -1, PREG_SPLIT_NO_EMPTY);
                $payload['Email'] = trim($emailList[0] ?? '');
            } else {
                $payload['Email'] = '';
            }

            // Sanear / Determinar IsCredit: si condicion_pago es CRE -> 1, CONT -> 0
            $condicion = strtoupper(trim((string)($branchData['Condicion_Pago'] ?? $branchData['condicion_pago'] ?? '')));
            if ($condicion === 'CRE' || str_starts_with($condicion, 'CRE')) {
                $payload['IsCredit'] = 1;
            } elseif ($condicion === 'CONT' || str_starts_with($condicion, 'CONT')) {
                $payload['IsCredit'] = 0;
            } elseif (isset($payload['IsCredit']) && $payload['IsCredit'] !== '' && $payload['IsCredit'] !== null) {
                $payload['IsCredit'] = (int)$payload['IsCredit'];
            } else {
                $rawCredit = $branchData['OtorgoCredito'] ?? $branchData['OtorgoCreditO'] ?? $branchData['otorgo_credito'] ?? 0;
                $payload['IsCredit'] = (int)$rawCredit;
            }

            // Mapear CreditDays desde Dias_Credito / dias_credito de la base de datos
            $rawDiasCredito = $branchData['Dias_Credito'] ?? $branchData['dias_credito'] ?? null;
            if ($rawDiasCredito !== null && $rawDiasCredito !== '') {
                $payload['CreditDays'] = (int)$rawDiasCredito;
            } elseif (isset($payload['CreditDays']) && $payload['CreditDays'] !== '') {
                $payload['CreditDays'] = (int)$payload['CreditDays'];
            }

            // Sanear IsActive: convertir 'A' -> 1, 'B'/'I' -> 0 o mantener entero
            if (isset($payload['IsActive']) && $payload['IsActive'] !== '') {
                $valActive = strtoupper((string)$payload['IsActive']);
                $payload['IsActive'] = in_array($valActive, ['A', '1', 'TRUE'], true) ? 1 : 0;
            } else {
                $payload['IsActive'] = 1;
            }

            // Sanear CustomerClassificationId (por defecto 1 = TIENDA si viene vacío o 0)
            if (empty($payload['CustomerClassificationId']) || (int)$payload['CustomerClassificationId'] <= 0) {
                $rawClasif = $branchData['Clasificacion'] ?? $branchData['clasificacion'] ?? 1;
                $payload['CustomerClassificationId'] = !empty($rawClasif) && (int)$rawClasif > 0 ? (int)$rawClasif : 1;
            } else {
                $payload['CustomerClassificationId'] = (int)$payload['CustomerClassificationId'];
            }

            // TaxRegimeCatalogId sin prefijo 'Z' (ej: 624) - siempre enviar la llave para evitar Undefined array key en PowerSales
            $regimen = trim((string)($payload['TaxRegimeCatalogId'] ?? $branchData['RegimenFiscal'] ?? $branchData['regimen_fiscal'] ?? ''));
            $payload['TaxRegimeCatalogId'] = $regimen !== '' ? preg_replace('/^Z/i', '', $regimen) : '';

            // Mapeo de opción de bloqueo hacia PowerSales
            $rawBloqueo = $branchData['IdOpcionBloqueo'] ?? $branchData['id_opcion_bloqueo'] ?? null;
            if ($rawBloqueo !== null && $rawBloqueo !== '') {
                $payload['IsEarlyOrderEnabled']   = (int)$rawBloqueo;
                $payload['IsCreatedOrderEnabled'] = (int)$rawBloqueo;
            } else {
                if (isset($payload['IsEarlyOrderEnabled']) && $payload['IsEarlyOrderEnabled'] !== '') {
                    $payload['IsEarlyOrderEnabled'] = (int)$payload['IsEarlyOrderEnabled'];
                }
                if (isset($payload['IsCreatedOrderEnabled']) && $payload['IsCreatedOrderEnabled'] !== '') {
                    $payload['IsCreatedOrderEnabled'] = (int)$payload['IsCreatedOrderEnabled'];
                }
            }

            // Sanear AccountBalance y CreditLimit (campos numéricos obligatorios en la BD de PowerSales)
            $rawBalance = $payload['AccountBalance'] ?? $branchData['Saldo_Actual'] ?? $branchData['saldo_actual'] ?? 0;
            $payload['AccountBalance'] = (is_numeric($rawBalance) && $rawBalance !== '') ? (float)$rawBalance : 0.0;

            $rawCreditLimit = $payload['CreditLimit'] ?? $branchData['Limite_Credito'] ?? $branchData['limite_credito'] ?? 0;
            $payload['CreditLimit'] = (is_numeric($rawCreditLimit) && $rawCreditLimit !== '') ? (float)$rawCreditLimit : 0.0;

            // Sanear Latitude y Longitude
            $rawLat = $payload['Latitude'] ?? 0;
            $payload['Latitude'] = (is_numeric($rawLat) && $rawLat !== '') ? (float)$rawLat : 0.0;

            $rawLng = $payload['Longitude'] ?? 0;
            $payload['Longitude'] = (is_numeric($rawLng) && $rawLng !== '') ? (float)$rawLng : 0.0;

            // Armar la dirección completa en Address1 a partir de Calle, Exterior, Interior, Colonia, Cod_Postal
            $partesDireccion = [];
            if (!empty($branchData['Calle'])) {
                $partesDireccion[] = trim((string)$branchData['Calle']);
            }
            if (!empty($branchData['Exterior'])) {
                $partesDireccion[] = '#' . trim((string)$branchData['Exterior']);
            }
            if (!empty($branchData['Interior'])) {
                $partesDireccion[] = 'Int ' . trim((string)$branchData['Interior']);
            }
            if (!empty($branchData['Colonia'])) {
                $partesDireccion[] = 'Col. ' . trim((string)$branchData['Colonia']);
            }
            if (!empty($branchData['Cod_Postal'])) {
                $partesDireccion[] = 'C.P. ' . trim((string)$branchData['Cod_Postal']);
            }

            $direccionCompleta = implode(', ', $partesDireccion);

            // Si Address1 está vacío o solo contiene la Calle, enriquecer con la dirección completa
            if (empty($payload['Address1']) || trim((string)$payload['Address1']) === trim((string)($branchData['Calle'] ?? ''))) {
                if (!empty($direccionCompleta)) {
                    $payload['Address1'] = $direccionCompleta;
                }
            }

            // En InvoiceAddress se envía únicamente el Código Postal (con fallback a ' ' si no hay CP para evitar error 500 en PowerSales por Column 'InvoiceAddress' cannot be null)
            $cp = trim((string)($branchData['Cod_Postal'] ?? $branchData['cod_postal'] ?? ''));
            $payload['InvoiceAddress'] = ($cp !== '' && $cp !== '0') ? $cp : ' ';

            if (empty($payload['Address2'])) {
                $municipio = $branchData['Municipio'] ?? $branchData['municipio'] ?? '';
                $ciudad    = $branchData['Ciudad'] ?? $branchData['ciudad'] ?? '';
                $payload['Address2'] = !empty($municipio) ? (string)$municipio : (!empty($ciudad) ? (string)$ciudad : ' ');
            }

            // Determinar BranchId: argumento $branchId, $branchData['BranchId'], o consolidado 99 (ignora 9 de proteo_db.field_mapping)
            $resolvedBranchId = $branchId
                ?? (!empty($branchData['BranchId']) ? (int)$branchData['BranchId'] : $defaultBranchId);

            // Resolver StateId y CityId mediante mapeo geográfico si existen
            $resolvedStateId = null;
            $resolvedCityId  = null;

            $cveCiudad = trim((string)($branchData['Ciudad'] ?? $branchData['ciudad'] ?? ''));
            if ($cveCiudad !== '') {
                $cityMapping = \App\Models\PowerSalesMappingCiudad::where('magic_cve_ciudad', $cveCiudad)
                    ->orWhere('magic_dsc_ciudad', $cveCiudad)
                    ->first();
                if ($cityMapping && ($cityMapping->ps_city_id || $cityMapping->ps_city_number)) {
                    $resolvedCityId = !empty($cityMapping->ps_city_id) ? (int)$cityMapping->ps_city_id : (int)$cityMapping->ps_city_number;
                    if ($cityMapping->ps_state_id) {
                        $resolvedStateId = (int)$cityMapping->ps_state_id;
                    }
                }
                if (!$resolvedStateId && $cityMapping && $cityMapping->magic_cve_estado) {
                    $stateMapping = \App\Models\PowerSalesMappingEstado::where('magic_clave', $cityMapping->magic_cve_estado)->first();
                    if ($stateMapping && $stateMapping->ps_state_id) {
                        $resolvedStateId = (int)$stateMapping->ps_state_id;
                    }
                }
            }

            // Fallback por Municipio si Ciudad no resolvió
            if (!$resolvedCityId) {
                $municipio = trim((string)($branchData['Municipio'] ?? $branchData['municipio'] ?? ''));
                if ($municipio !== '') {
                    $cityMapping = \App\Models\PowerSalesMappingCiudad::where('magic_dsc_ciudad', $municipio)
                        ->orWhere('magic_cve_ciudad', $municipio)
                        ->first();
                    if ($cityMapping && ($cityMapping->ps_city_id || $cityMapping->ps_city_number)) {
                        $resolvedCityId = !empty($cityMapping->ps_city_id) ? (int)$cityMapping->ps_city_id : (int)$cityMapping->ps_city_number;
                        if (!$resolvedStateId && $cityMapping->ps_state_id) {
                            $resolvedStateId = (int)$cityMapping->ps_state_id;
                        }
                    }
                }
            }

            if (!$resolvedStateId) {
                $cveEstado = trim((string)($branchData['Estado'] ?? $branchData['estado'] ?? ''));
                if ($cveEstado !== '') {
                    $stateMapping = \App\Models\PowerSalesMappingEstado::where('magic_clave', $cveEstado)
                        ->orWhere('magic_descripcion', $cveEstado)
                        ->first();
                    if ($stateMapping && $stateMapping->ps_state_id) {
                        $resolvedStateId = (int)$stateMapping->ps_state_id;
                    }
                }
            }

            if ($resolvedStateId) {
                $payload['StateId'] = $resolvedStateId;
            }
            if ($resolvedCityId) {
                $payload['CityId'] = $resolvedCityId;
            }

            // PowerSales /customers requiere campos especificos no-nulos en su BD.
            $defaults = [
                'PriceListNumber'        => 'Precio_Venta',
                'BranchId'               => $resolvedBranchId,
                'CallDay'                => 0,
                'DayOffSet'              => 0,
                'DefaultPaymentTypeId'   => 1,
                'IsEarlyOrderEnabled'    => 0,
                'IsCreatedOrderEnabled'  => 0,
                'IsPOMandatory'          => 0,
                'IsPriorityEnabled'      => 0,
                'IsProspect'             => 0,
                'IsSignatureMandatory'   => 0,
                'IsTop10Enabled'         => 0,
                'IsCredit'               => 0,
                'CreditDays'             => 0,
                'IsActive'               => 1,
                'CustomerTypeId'         => 1,
                'ChannelId'              => 1,
                'BannerId'               => 1,
                'StateId'                => 1,
                'CityId'                 => 1,
                'LocationId'             => 1,
                'Top10Id'                => 1,
                'CustomerClassificationId' => 1,
                'ParentCustomerId'       => 0,
                'PriceListId'            => 1,
                'ProductListsId'         => 1,
                'RouteId'                => 1,
                'RouteNumber'            => 1,
                'Address1'               => ' ',
                'Address2'               => ' ',
                'Cellphone'              => ' ',
                'LeftStreet'             => ' ',
                'RightStreet'            => ' ',
                'UniqueId'               => ' ',
                'InvoiceAddress'         => ' ',
                'AccountBalance'         => 0.0,
                'CreditLimit'            => 0.0,
                'Latitude'               => 0.0,
                'Longitude'              => 0.0,
            ];

            foreach ($defaults as $key => $defaultVal) {
                if (!isset($payload[$key]) || $payload[$key] === '') {
                    $payload[$key] = $defaultVal;
                }
            }

            // Lista de precios fija: siempre Id 3 (Precio_Especial) segun GET /pricelists de PowerSales
            $payload['PriceListId']     = 3;
            $payload['PriceListNumber'] = 'Precio_Especial';
            // BranchId consolidado de Unidata (por defecto 99), prevalece sobre proteo_db.field_mapping
            $payload['BranchId']        = $resolvedBranchId;
        } catch (Throwable $e) {
            $err = $this->cleanUtf8($e->getMessage());
            $this->logger()->error("PowerSales /customers [{$ref}] EXCEPCION armando payload: " . $err);
            $this->saveAudit('cliente', '/customers', (string) $ref, [], false, null, 'EXCEPCION armando payload: ' . $err);
            return [
                'success'   => false,
                'branch_id' => $resolvedBranchId,
                'message'   => 'Error preparando datos: ' . $err,
            ];
        }

        if ($dryRun) {
            return [
                'success'   => true,
                'dry_run'   => true,
                'branch_id' => $resolvedBranchId,
                'payload'   => $payload,
                'message'   => 'Simulación (--dry-run): payload armado sin enviar POST a PowerSales.',
            ];
        }

        $postResult = $this->post('cliente', '/customers', $payload, (string) $ref);

        return [
            'success'   => $postResult['success'] ?? false,
            'branch_id' => $resolvedBranchId,
            'payload'   => $payload,
            'message'   => $postResult['message'] ?? '',
            'status'    => $postResult['status'] ?? null,
        ];
    }

    /**
     * Obtiene los Estados desde la API de PowerSales (con cache de 24h).
     */
    public function fetchPowerSalesStates(bool $forceRefresh = false): array
    {
        if ($forceRefresh) {
            Cache::forget('powersales_states');
        }

        return Cache::remember('powersales_states', now()->addHours(24), function () {
            try {
                $response = Http::withToken($this->token())
                    ->acceptJson()
                    ->timeout(15)
                    ->get($this->baseUrl() . '/state');

                if ($response->successful()) {
                    return $response->json('data') ?? [];
                }
                $this->logger()->error("PowerSales GET /state respondió {$response->status()}: " . $response->body());
            } catch (Throwable $e) {
                $this->logger()->error("PowerSales GET /state EXCEPCION: " . $e->getMessage());
            }
            return [];
        });
    }

    /**
     * Obtiene las Ciudades desde la API de PowerSales (con cache de 24h).
     */
    public function fetchPowerSalesCities(bool $forceRefresh = false): array
    {
        if ($forceRefresh) {
            Cache::forget('powersales_cities');
        }

        return Cache::remember('powersales_cities', now()->addHours(24), function () {
            try {
                $response = Http::withToken($this->token())
                    ->acceptJson()
                    ->timeout(25)
                    ->get($this->baseUrl() . '/city');

                if ($response->successful()) {
                    return $response->json('data') ?? [];
                }
                $this->logger()->error("PowerSales GET /city respondió {$response->status()}: " . $response->body());
            } catch (Throwable $e) {
                $this->logger()->error("PowerSales GET /city EXCEPCION: " . $e->getMessage());
            }
            return [];
        });
    }

    /**
     * Sincroniza los catalogos de Magic (tabgen Tipo='ES' y ciudades) hacia las tablas locales de mapeo.
     */
    public function syncMagicGeografia(): array
    {
        $conn = null;
        try {
            $cm = app(\App\Services\BranchConnectionManager::class);
            $branches = $cm->getActiveBranches();
            foreach ($branches as $b) {
                try {
                    $c = $cm->connect($b->code);
                    $c->select("SELECT 1 FROM tabgen LIMIT 1");
                    $conn = $c;
                    break;
                } catch (Throwable $e) {
                    continue;
                }
            }
        } catch (Throwable $e) {}

        if (!$conn) {
            try {
                $conn = DB::connection('aiesa');
            } catch (Throwable $e) {}
        }

        $estadosCount = 0;
        $ciudadesCount = 0;

        if ($conn) {
            $estados = $conn->select("SELECT TRIM(Clave) as Clave, TRIM(Descripcion) as Descripcion FROM tabgen WHERE Tipo = 'ES'");
            foreach ($estados as $e) {
                \App\Models\PowerSalesMappingEstado::firstOrCreate(
                    ['magic_clave' => $e->Clave],
                    ['magic_descripcion' => $e->Descripcion]
                );
                $estadosCount++;
            }

            $ciudades = $conn->select("SELECT TRIM(Cve_Ciudad) as Cve_Ciudad, TRIM(Dsc_Ciudad) as Dsc_Ciudad, TRIM(Cve_Estado) as Cve_Estado, TRIM(Cve_Pais) as Cve_Pais FROM ciudades");
            foreach ($ciudades as $c) {
                \App\Models\PowerSalesMappingCiudad::firstOrCreate(
                    ['magic_cve_ciudad' => $c->Cve_Ciudad],
                    [
                        'magic_dsc_ciudad' => $c->Dsc_Ciudad,
                        'magic_cve_estado' => $c->Cve_Estado,
                        'magic_cve_pais'   => $c->Cve_Pais ?: 'MEX',
                    ]
                );
                $ciudadesCount++;
            }
        }

        return [
            'estados'  => $estadosCount,
            'ciudades' => $ciudadesCount,
        ];
    }

    /**
     * Normaliza un string para comparaciones difusas (sin acentos, mayúsculas, alfanumérico).
     */
    protected function normalizeGeoString(?string $str): string
    {
        if ($str === null || $str === '') {
            return '';
        }
        $clean = @iconv('UTF-8', 'ASCII//TRANSLIT', $str) ?: $str;
        $clean = strtoupper(trim($clean));
        return (string) preg_replace('/[^A-Z0-9]/', '', $clean);
    }

    /**
     * Mapeo automático de estados de Magic contra PowerSales.
     */
    public function autoMatchEstados(): int
    {
        $psStates = $this->fetchPowerSalesStates();
        if (empty($psStates)) {
            return 0;
        }

        $unmapped = \App\Models\PowerSalesMappingEstado::whereNull('ps_state_id')->get();
        $matchedCount = 0;

        foreach ($unmapped as $estado) {
            $mClave = strtoupper(trim($estado->magic_clave));
            $mNorm  = $this->normalizeGeoString($estado->magic_descripcion);

            $bestMatch = null;
            foreach ($psStates as $ps) {
                $psNorm = $this->normalizeGeoString($ps['Name'] ?? '');
                $psCol  = strtoupper(trim($ps['StatesCol'] ?? ''));

                // 1. Clave == StatesCol (ej. JAL == JAL, BCN == BCN)
                if ($mClave !== '' && $psCol !== '' && $mClave === $psCol) {
                    $bestMatch = $ps;
                    break;
                }

                // 2. Coincidencia exacta de nombre normalizado
                if ($mNorm !== '' && $mNorm === $psNorm) {
                    $bestMatch = $ps;
                    break;
                }

                // 3. Contenido mutuo (ej. COAHUILA dentro de COAHUILA DE ZARAGOZA)
                if ($mNorm !== '' && $psNorm !== '') {
                    if (str_contains($psNorm, $mNorm) || str_contains($mNorm, $psNorm)) {
                        $bestMatch = $ps;
                        break;
                    }
                }

                // 4. Similaridad fonética/texto >= 85%
                if ($mNorm !== '' && $psNorm !== '') {
                    similar_text($mNorm, $psNorm, $perc);
                    if ($perc >= 85) {
                        $bestMatch = $ps;
                        break;
                    }
                }
            }

            if ($bestMatch) {
                $estado->update([
                    'ps_state_id'     => $bestMatch['Id'],
                    'ps_state_name'   => $bestMatch['Name'] ?? '',
                    'ps_state_number' => $bestMatch['StateNumber'] ?? '',
                    'ps_states_col'   => $bestMatch['StatesCol'] ?? '',
                ]);
                $matchedCount++;
            }
        }

        return $matchedCount;
    }

    /**
     * Mapeo automático de ciudades de Magic contra PowerSales.
     */
    public function autoMatchCiudades(?string $magicCveEstado = null): int
    {
        $psCities = $this->fetchPowerSalesCities();
        if (empty($psCities)) {
            return 0;
        }

        // Agrupar ciudades de PS por StateId para búsqueda rápida O(1)
        $psCitiesByState = [];
        foreach ($psCities as $city) {
            $stateId = (int) ($city['StateId'] ?? 0);
            $psCitiesByState[$stateId][] = $city;
        }

        $query = \App\Models\PowerSalesMappingCiudad::whereNull('ps_city_id');
        if ($magicCveEstado !== null && $magicCveEstado !== '') {
            $query->where('magic_cve_estado', $magicCveEstado);
        }

        $unmapped = $query->get();
        $matchedCount = 0;

        // Cachear mapeos de estados Magic -> ps_state_id
        $stateMap = \App\Models\PowerSalesMappingEstado::whereNotNull('ps_state_id')
            ->pluck('ps_state_id', 'magic_clave')
            ->toArray();

        foreach ($unmapped as $ciudad) {
            $psStateId = $stateMap[$ciudad->magic_cve_estado] ?? null;
            if (!$psStateId || !isset($psCitiesByState[$psStateId])) {
                continue;
            }

            $cNorm = $this->normalizeGeoString($ciudad->magic_dsc_ciudad);
            if ($cNorm === '') {
                continue;
            }

            $bestMatch = null;
            foreach ($psCitiesByState[$psStateId] as $psCity) {
                $psNameNorm = $this->normalizeGeoString($psCity['Name'] ?? '');
                if ($cNorm === $psNameNorm) {
                    $bestMatch = $psCity;
                    break;
                }
                if (similar_text($cNorm, $psNameNorm, $perc) && $perc >= 90) {
                    $bestMatch = $psCity;
                    break;
                }
            }

            if ($bestMatch) {
                $ciudad->update([
                    'ps_city_id'     => $bestMatch['Id'],
                    'ps_city_name'   => $bestMatch['Name'] ?? '',
                    'ps_city_number' => $bestMatch['CityNumber'] ?? '',
                    'ps_state_id'    => $psStateId,
                ]);
                $matchedCount++;
            }
        }

        return $matchedCount;
    }

    /**
     * Sanitiza recursivamente cualquier estructura de datos para asegurar codificación UTF-8 válida.
     */
    public function cleanUtf8(mixed $data): mixed
    {
        if (is_string($data)) {
            if (!mb_check_encoding($data, 'UTF-8')) {
                $converted = @mb_convert_encoding($data, 'UTF-8', 'Windows-1252, ISO-8859-1');
                if ($converted !== false && mb_check_encoding($converted, 'UTF-8')) {
                    return $converted;
                }
                return mb_convert_encoding($data, 'UTF-8', 'UTF-8');
            }
            return $data;
        }

        if (is_array($data)) {
            $result = [];
            foreach ($data as $k => $v) {
                $cleanKey = is_string($k) ? $this->cleanUtf8($k) : $k;
                $result[$cleanKey] = $this->cleanUtf8($v);
            }
            return $result;
        }

        if (is_object($data)) {
            $arr = (array) $data;
            return (object) $this->cleanUtf8($arr);
        }

        return $data;
    }
}
