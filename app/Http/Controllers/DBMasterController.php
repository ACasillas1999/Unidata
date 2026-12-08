<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Log;
use App\Console\Commands\SyncDbMaster;
use App\Models\MatrizHomologacion;
use App\Models\DbMasterArticle;
use App\Models\DbMasterSyncHistory;
use App\Services\BranchConnectionManager;
use App\Services\PowerSalesService;
use App\Support\ArticuloFieldMap;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class DBMasterController extends Controller
{
    public function __construct(
        protected PowerSalesService $powerSales,
        protected BranchConnectionManager $connectionManager
    ) {}

    /**
     * Obtiene el listado de sucursales activas y sus columnas correspondientes.
     */
    private function getDynamicBranches(): array
    {
        $activeBranches = \App\Models\Branch::query()->active()->get();
        $physicalCols = MatrizHomologacion::getPhysicalBranchColumns();
        
        $branches = [];
        foreach ($activeBranches as $branch) {
            $colName = MatrizHomologacion::resolveColumnName($branch->code);
            if (in_array($colName, $physicalCols)) {
                $branches[strtoupper($branch->name)] = [
                    'col'  => $colName,
                    'code' => $branch->code,
                    'name' => $branch->name,
                ];
            }
        }
        return $branches;
    }

    public function index(Request $request): View
    {
        $search  = trim((string) $request->string('q'));
        $perPage = (int) $request->input('per_page', 50);
        if (!in_array($perPage, [50, 100, 250, 500])) {
            $perPage = 50;
        }

        $sort = strtolower($request->input('sort', 'clave'));
        $dir  = strtolower($request->input('dir', 'asc')) === 'desc' ? 'desc' : 'asc';

        $sortMap = [
            'clave'            => 'clave',
            'descripcion'      => 'descripcion',
            'unidad_medida'    => 'unidad_medida',
            'linea'            => 'linea',
            'clasificacion'    => 'clasificacion',
            'area'             => 'area',
            'precio_lista'     => 'precio_lista',
            'precio_venta'     => 'precio_venta',
            'des_precio_venta' => 'des_precio_venta',
            'precio_especial'  => 'precio_especial',
            'precio4'          => 'precio4',
            'costo_venta'      => 'costo_venta',
            'costo_promedio'   => 'costo_promedio',
        ];

        $orderCol = $sortMap[$sort] ?? 'clave';

        $error    = null;
        $articles = new LengthAwarePaginator([], 0, $perPage);
        $stats    = ['universo' => 0, 'last_sync' => 'Nunca'];
        $branches = [];

        try {
            $branches = $this->getDynamicBranches();
            $query = DbMasterArticle::query();

            if ($search !== '') {
                $query->where(function ($q) use ($search) {
                    $q->where('clave', 'LIKE', "%{$search}%")
                      ->orWhere('descripcion', 'LIKE', "%{$search}%");
                });
            }

            $query->orderBy($orderCol, $dir);
            $paginator = $query->paginate($perPage)->withQueryString();

            // Obtenemos los colores específicos de cada sucursal para la página actual
            $colorBranchMapByClave = [];
            // ED-02: las sucursales son latin1; una clave con caracteres fuera de latin1 (emoji)
            // hace fallar todo el whereIn (error 3988). Esas claves no existen en sucursal: se omiten.
            $claves = $paginator->getCollection()->pluck('clave')->filter()
                ->filter(fn ($c) => \App\Rules\Latin1::cabe((string) $c))
                ->values()->toArray();

            if (!empty($claves)) {
                $activeBranchModels = $this->connectionManager->getActiveBranches();
                foreach ($activeBranchModels as $bModel) {
                    try {
                        $conn = $this->connectionManager->connect($bModel->code);
                        $branchColors = $conn->table('articulo')
                            ->whereIn('Clave_Articulo', $claves)
                            ->select('Clave_Articulo', 'Color')
                            ->get();

                        foreach ($branchColors as $bc) {
                            if ($bc->Color !== null) {
                                $colorBranchMapByClave[$bc->Clave_Articulo][$bModel->code] = (int)$bc->Color;
                            }
                        }
                    } catch (\Throwable $tb) {
                        Log::warning("No se pudo obtener color de sucursal {$bModel->code}: " . $tb->getMessage());
                    }
                }
            }

            $paginator->getCollection()->transform(function ($item) use ($branches, $colorBranchMapByClave) {
                $out = (object) $item->toArray();
                $out->Codigo_Deasa      = $item->clave;
                $out->Descripcion_Deasa = $item->descripcion;
                $out->color_branch      = $colorBranchMapByClave[$item->clave] ?? [];
                foreach ($branches as $info) {
                    $out->{$info['col']} = 'ACTIVO';
                }
                return $out;
            });

            $articles = $paginator;
            $stats['universo'] = $paginator->total();

            $lastSync = DbMasterSyncHistory::orderBy('created_at', 'DESC')->first();
            $stats['last_sync'] = $lastSync ? $lastSync->created_at->format('d/m/Y H:i') : 'Nunca';

        } catch (\Throwable $e) {
            file_put_contents(storage_path('logs/sync_dbmaster_error.log'), $e->getMessage() . PHP_EOL . $e->getTraceAsString());
            $error = 'Error consultando la base de datos maestra: ' . $e->getMessage();
        }

        return view('db_master.index', [
            'articles' => $articles,
            'error'    => $error,
            'search'   => $search,
            'sort'     => $sort,
            'dir'      => $dir,
            'stats'    => $stats,
            'per_page' => $perPage,
            'branches' => $branches,
        ]);
    }

    /**
     * Actualiza un articulo del Maestro (edicion manual desde el modal), replica el
     * cambio a todas las sucursales activas y sincroniza a PowerSales.
     */
    public function updateManual(Request $request, $id)
    {
        $article = DbMasterArticle::find($id);
        if (!$article) {
            return response()->json(['success' => false, 'message' => 'Artículo no encontrado.'], 404);
        }

        // ED-04: si la clave tiene caracteres que las sucursales (latin1) no aceptan, el artículo
        // no puede existir ahí; guardar solo el maestro lo dejaría distinto a las sucursales.
        if (!\App\Rules\Latin1::cabe((string) $article->clave)) {
            return response()->json([
                'success' => false,
                'message' => "La clave \"{$article->clave}\" tiene caracteres que las sucursales no aceptan (emojis o símbolos especiales), "
                           . 'así que este artículo no se puede replicar. Hay que darlo de alta de nuevo con una clave válida.',
            ], 422);
        }

        $latin1 = new \App\Rules\Latin1();

        // ED-07: mismas reglas de catálogo que el alta (ART-07). Solo aplican a lo que el modal manda (lo que cambió).
        \App\Support\ArticuloValidacion::normalizarCatalogo($request);
        $sustitutoExiste = \App\Support\ArticuloValidacion::sustitutoExiste((string) $article->clave);
        $areaRules = ['sometimes', 'required', 'integer'];
        if ($request->has('area')) {
            $areaRules[] = \Illuminate\Validation\Rule::in(\App\Support\ArticuloValidacion::areasValidas($this->connectionManager));
        }

        $data = $request->validate([
            'descripcion'         => ['sometimes', 'required', 'string', 'max:200', $latin1], // ED-05
            'linea'               => ['sometimes', 'required', 'string', 'max:4', 'regex:/^[A-Z0-9]+$/'],
            'clasificacion'       => ['sometimes', 'required', 'string', 'max:6', $latin1],
            'area'                => $areaRules,
            'unidad_medida'       => ['sometimes', 'required', 'string', 'max:4', 'regex:/^[A-Z0-9]+$/'],
            'color'               => 'nullable|integer|between:0,9',
            'color_branch'        => 'nullable|array',
            'color_branch.*'      => 'nullable|integer|between:0,9',
            'protocolo'           => 'nullable|boolean',
            'articulo_kit'        => 'nullable|boolean',
            'articulo_serie'      => 'nullable|boolean',
            'habilitado'          => 'nullable|boolean',
            'mn_usd'              => 'nullable|string|max:10',
            'precio_lista'        => 'nullable|numeric|min:0|max:99999999999',
            'porcentaje_pv'       => 'nullable|numeric',
            'precio_venta'        => 'nullable|numeric|min:0|max:99999999999',
            'des_precio_venta'    => 'nullable|numeric',
            'precio_especial'     => 'nullable|numeric|min:0|max:99999999999',
            'desc_precio_espec'   => 'nullable|numeric|between:0,100',
            'precio4'             => 'nullable|numeric|min:0|max:99999999999',
            'desc_precio4'        => 'nullable|numeric|between:0,100',
            'precio_minimo'       => 'nullable|numeric|min:0|max:99999999999',
            'desc_precio_minimo'  => 'nullable|numeric|between:0,100',
            'precio_tope'         => 'nullable|numeric|min:0|max:99999999999',
            'desc_proveedor'      => 'nullable|numeric|between:0,100',
            'precio_gerente'      => 'nullable|numeric|min:0|max:99999999999',
            'porcetaje_descuento' => 'nullable|numeric|between:0,100',
            'margen_minimo'       => 'nullable|numeric',
            'costo_venta'         => 'nullable|numeric',
            'costo_promedio'      => 'nullable|numeric',
            'costo_promedio_ant'  => 'nullable|numeric',
            'inventario_maximo'   => 'nullable|numeric|min:0',
            'inventario_minimo'   => 'nullable|numeric|min:0',
            'punto_reorden'       => 'nullable|numeric',
            'ubicacion'           => ['nullable', 'string', 'max:10', $latin1],
            'peso'                => 'nullable|numeric|min:0',
            'std_pack'            => 'nullable|numeric',
            'costo_ult_compra'    => 'nullable|numeric',
            'fecha_ult_compra'    => 'nullable|date',
            'costo_compra_ant'    => 'nullable|numeric',
            'idsat'               => ['nullable', 'string', 'regex:/^[0-9]{8}$/'],
            'id_impuesto_sat'     => 'nullable|string|max:3',
            'iva'                 => ['nullable', 'numeric', 'in:0,8,16'],
            'id_tipo_factor'      => 'nullable|string|max:10',
            'sustituto'           => ['nullable', 'string', 'max:40', $latin1, $sustitutoExiste],
            'sustituto1'          => ['nullable', 'string', 'max:40', $latin1, $sustitutoExiste],
            'sustituto2'          => ['nullable', 'string', 'max:40', $latin1, $sustitutoExiste],
            'en_promocion'        => 'nullable|boolean',
            'critico'             => 'nullable|boolean',
            'control_pedimentos'  => 'nullable|boolean',
        ], \App\Support\ArticuloValidacion::mensajes(), \App\Support\ArticuloValidacion::atributos());

        // ED-09: el modal solo manda lo que cambió; si falta uno de los dos se compara con lo guardado.
        // Máximo en 0 se toma como "sin máximo definido".
        $invMin = array_key_exists('inventario_minimo', $data) ? $data['inventario_minimo'] : $article->inventario_minimo;
        $invMax = array_key_exists('inventario_maximo', $data) ? $data['inventario_maximo'] : $article->inventario_maximo;
        if ($invMin !== null && $invMax !== null && (float) $invMax > 0 && (float) $invMin > (float) $invMax) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'inventario_minimo' => 'El inventario mínimo (' . (float) $invMin . ') no puede ser mayor que el máximo (' . (float) $invMax . ').',
            ]);
        }

        // ED-07: línea o unidad que ningún artículo del maestro usa → pedir confirmación (no bloquea:
        // se crean líneas reales nuevas). El modal reenvía con confirmar_catalogo=1.
        if (!$request->boolean('confirmar_catalogo')) {
            $nuevos = \App\Support\ArticuloValidacion::catalogoNuevo($data['linea'] ?? null, $data['unidad_medida'] ?? null);
            if (!empty($nuevos)) {
                return response()->json(['success' => false, 'confirmar_catalogo' => $nuevos]);
            }
        }

        // ED-12: antes de guardar, avisar si el artículo no existe en alguna sucursal (ahí no se
        // actualizaría nada). Sucursal que no responde no se pregunta: sale como ✗ en el resultado.
        if (!$request->boolean('confirmar_sucursales')) {
            $faltantes = [];
            foreach ($this->connectionManager->getActiveBranches() as $branch) {
                try {
                    $existe = $this->connectionManager->connect($branch->code)
                        ->table('articulo')->where('Clave_Articulo', $article->clave)->exists();
                    if (!$existe) {
                        $faltantes[] = $branch->name;
                    }
                } catch (\Throwable $e) {
                    continue;
                }
            }
            if (!empty($faltantes)) {
                return response()->json([
                    'success'              => false,
                    'confirmar_sucursales' => $faltantes,
                    'clave'                => $article->clave,
                ]);
            }
        }

        try {
            $colorBranchMap = $request->input('color_branch', []);
            unset($data['color_branch']);

            // ED-05: campos que el usuario vació en este guardado (llegan como null).
            // Las sucursales no aceptan NULL (columnas NOT NULL): texto → '', número → 0, fechas no se mandan.
            $branchMap = ArticuloFieldMap::map();
            $camposTexto = ['descripcion', 'unidad_medida', 'linea', 'clasificacion', 'mn_usd', 'idsat', 'id_impuesto_sat',
                'id_tipo_factor', 'sustituto', 'sustituto1', 'sustituto2', 'ubicacion', 'articulo_conversion',
                'clave_proveedor_1', 'clave_prov_2', 'clave_prov_3'];
            $vaciadosSucursal = [];
            foreach ($data as $campo => $valor) {
                if (($valor === null || $valor === '') && isset($branchMap[$campo]) && !str_starts_with($campo, 'fecha_') && $campo !== 'color') {
                    $vaciadosSucursal[$branchMap[$campo]] = in_array($campo, $camposTexto, true) ? '' : 0;
                }
            }

            if (array_key_exists('mn_usd', $data) && $data['mn_usd'] !== null && $data['mn_usd'] !== '') {
                $isUsd = in_array(strtoupper(trim((string)$data['mn_usd'])), ['U', '1', 'USD'], true);
                $data['mn_usd'] = $isUsd ? 'U' : 'M';
            }

            // SIEMPRE se recalculan las fórmulas de precios a 2 decimales
            $pLista = (float)($data['precio_lista'] ?? $article->precio_lista ?? 0);
            $d4     = (float)($data['desc_precio4'] ?? $article->desc_precio4 ?? 0);
            $dEsp   = (float)($data['desc_precio_espec'] ?? $article->desc_precio_espec ?? 0);
            $pPV    = (float)($data['porcentaje_pv'] ?? $article->porcentaje_pv ?? 5.27);
            $dProv  = (float)($data['desc_proveedor'] ?? $article->desc_proveedor ?? 0);
            $pDesc  = (float)($data['porcetaje_descuento'] ?? $article->porcetaje_descuento ?? 0);

            $calcPrecio4         = round($pLista * (100 - $d4) / 100, 2);
            $calcPrecioEsp       = round($pLista * (100 - $dEsp) / 100, 2);
            $calcPrecioGerente   = round($pLista * (100 - $dProv) / 100, 2);
            $calcPrecioTope      = round($pLista * (100 - $pDesc) / 100, 2);

            $pEspCalc            = $pLista * (100 - $dEsp) / 100;
            $calcPrecioVenta     = round($pEspCalc * (1 + $pPV / 100), 2);
            $calcDescVenta       = \App\Support\ArticuloValidacion::descPrecioVenta($pLista, $calcPrecioVenta); // AU-04

            // Validación de campos calculados enviados fuera de pantalla (SRV)
            $erroresCalculados = [];
            if ($request->has('precio_venta') && $request->input('precio_venta') !== null && $request->input('precio_venta') !== '') {
                $reqPrecioVenta = (float)$request->input('precio_venta');
                if (abs($reqPrecioVenta - $calcPrecioVenta) > 0.05) {
                    $erroresCalculados['precio_venta'] = 'El precio de venta (' . $reqPrecioVenta . ') no coincide con el cálculo matemático (' . $calcPrecioVenta . ').';
                }
            }

            if ($request->has('des_precio_venta') && $request->input('des_precio_venta') !== null && $request->input('des_precio_venta') !== '') {
                $reqDescVenta = (float)$request->input('des_precio_venta');
                if (abs($reqDescVenta - $calcDescVenta) > 0.05) {
                    $erroresCalculados['des_precio_venta'] = 'El descuento de precio de venta (' . $reqDescVenta . '%) no coincide con el cálculo matemático (' . $calcDescVenta . '%).';
                }
            }

            // ED-08: el precio de venta calculado debe caber en la columna decimal(15,4) de master
            if ($calcPrecioVenta > 99999999999) {
                $erroresCalculados['precio_lista'] = 'El precio de venta calculado (' . number_format($calcPrecioVenta, 2) . ') supera el máximo permitido (99,999,999,999). Revisa el precio de lista y el porcentaje de venta.';
            }

            if (!empty($erroresCalculados)) {
                throw \Illuminate\Validation\ValidationException::withMessages($erroresCalculados);
            }

            $data['precio4']          = $calcPrecio4;
            $data['precio_especial']  = $calcPrecioEsp;
            $data['precio_gerente']   = $calcPrecioGerente;
            $data['precio_tope']      = $calcPrecioTope;
            $data['precio_venta']     = $calcPrecioVenta;
            $data['des_precio_venta'] = $calcDescVenta;
            unset($data['porcentaje_pv']);

            // ED-02: color base antes del cambio, para saber qué sucursales tienen color propio
            $colorAnterior = $article->color;
            $cambioColorBase = array_key_exists('color', $data);

            $article->update($data);

            // Replicar a sucursales activas (usando el articulo completo ya actualizado)
            $branchData = ArticuloFieldMap::toBranchFormat($article->fresh()->toArray());
            $branches   = $this->connectionManager->getActiveBranches();
            $branchResults = [];

            foreach ($branches as $branch) {
                try {
                    $conn = $this->connectionManager->connect($branch->code);
                    $existingCols = $conn->getSchemaBuilder()->getColumnListing('articulo');
                    $localBranchData = array_intersect_key($branchData, array_flip($existingCols));
                    $localBranchData = array_filter($localBranchData, fn($v) => $v !== null);
                    // ED-05: lo que el usuario vació se manda vacío ('' o 0) en lugar de omitirse
                    foreach ($vaciadosSucursal as $col => $vacio) {
                        if (!array_key_exists($col, $localBranchData) && in_array($col, $existingCols, true)) {
                            $localBranchData[$col] = $vacio;
                        }
                    }

                    // ED-02: el Color de la sucursal solo se toca si el usuario cambió colores.
                    // - Eligió color para esta sucursal → ese color ("Usar Color Base" → el base).
                    // - Cambió el color base → solo si la sucursal usaba el base anterior (sin color propio).
                    // - Si no, no se manda Color y la sucursal conserva el suyo.
                    $colorBase = $localBranchData['Color'] ?? null;
                    unset($localBranchData['Color']);
                    if (is_array($colorBranchMap) && array_key_exists($branch->code, $colorBranchMap)) {
                        $elegido = $colorBranchMap[$branch->code];
                        if ($elegido !== '' && $elegido !== null) {
                            $localBranchData['Color'] = (int) $elegido;
                        } elseif ($colorBase !== null) {
                            $localBranchData['Color'] = (int) $colorBase;
                        }
                    } elseif ($cambioColorBase && $colorBase !== null && in_array('Color', $existingCols, true)) {
                        $colorSucursal = $conn->table('articulo')->where('Clave_Articulo', $article->clave)->value('Color');
                        if ($colorSucursal === null || (int) $colorSucursal === (int) $colorAnterior) {
                            $localBranchData['Color'] = (int) $colorBase;
                        }
                    }

                    $filas = $conn->table('articulo')->where('Clave_Articulo', $article->clave)->update($localBranchData);
                    // ED-12: MySQL da 0 filas si la clave no existe, pero también si ya tenía esos mismos valores.
                    // Solo en ese caso se pregunta si existe, para no marcar ✓ sin haber actualizado nada.
                    if ($filas === 0 && !$conn->table('articulo')->where('Clave_Articulo', $article->clave)->exists()) {
                        $branchResults[] = "⚠ {$branch->name}: el artículo no existe en esta sucursal (no se actualizó)";
                    } else {
                        $branchResults[] = "✓ {$branch->name}";
                    }
                } catch (\Throwable $e) {
                    $branchResults[] = "✗ {$branch->name}: " . $this->friendlyDbError($e);
                }
            }

            // Sync a PowerSales con el articulo ya actualizado completo (no solo los campos editados)
            $fullBranchData = ArticuloFieldMap::toBranchFormat($article->fresh()->toArray());
            $this->powerSales->syncArticulo($fullBranchData);
            $this->powerSales->syncPriceListHeaders();
            $this->powerSales->syncArticuloPriceListDetails($fullBranchData);
            $this->powerSales->syncDiscountListHeaders();
            $this->powerSales->syncArticuloDiscountListDetails($fullBranchData);

            $message = 'Artículo actualizado en Maestro. Detalle de sucursales: ' . implode(' | ', $branchResults);

            return response()->json(['success' => true, 'message' => $message, 'branch_results' => $branchResults]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // ED-08: no mostrar el SQL al usuario; el detalle queda en el log
            Log::error('Error al actualizar artículo ' . $id, ['error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'No se pudo actualizar el artículo. Intenta de nuevo o contacta a sistemas.'], 500);
        }
    }

    /**
     * Convierte un error de BD (con SQL y datos completos) en un mensaje corto y legible.
     */
    private function friendlyDbError(\Throwable $e): string
    {
        $msg = $e->getMessage();

        if (str_contains($msg, 'command denied')) {
            return 'sin permisos de escritura (usuario de solo lectura)';
        }
        if (preg_match("/Column '([^']+)' cannot be null/i", $msg, $m)) {
            return "el campo '{$m[1]}' no admite nulos en esta sucursal";
        }

        $pos = strpos($msg, '(Connection:');
        return $pos !== false ? trim(substr($msg, 0, $pos)) : $msg;
    }

    /** Candado por permiso de la pantalla Roles (los botones se ocultan en la vista; esto cierra la URL directa). */
    private function autorizar(string $permiso, string $mensaje): void
    {
        abort_unless(auth()->user()?->hasPermission($permiso), 403, $mensaje);
    }

    /**
     * Inicia la sincronización en background (no bloquea el request)
     */
    public function sync()
    {
        $this->autorizar('actions.db_master_sync', 'No tienes permiso para sincronizar el maestro.');

        $statusFile = SyncDbMaster::statusFile();

        // Si ya hay una corriendo, no duplicar
        if (file_exists($statusFile)) {
            $data = json_decode(file_get_contents($statusFile), true);
            if (isset($data['status']) && $data['status'] === 'running') {
                return response()->json(['status' => 'already_running', 'message' => 'Ya hay una sincronización en progreso.']);
            }
        }

        // Estado inicial
        file_put_contents($statusFile, json_encode([
            'status'     => 'running',
            'message'    => 'Iniciando sincronización...',
            'step'       => 0,
            'total'      => 0,
            'updated_at' => time(),
        ], JSON_UNESCAPED_UNICODE));

        // Lanzar proceso de fondo (no muere si cierras la pestaña ni bloquea el servidor)
        \App\Support\BackgroundProcess::artisan('unidata:sync-dbmaster', storage_path('logs/sync_dbmaster_bg.log'));

        return response()->json(['status' => 'started']);
    }

    /**
     * Polling: retorna JSON con el estado actual del proceso de fondo
     */
    public function syncStatus()
    {
        $statusFile = SyncDbMaster::statusFile();
        if (!file_exists($statusFile)) {
            return response()->json(['status' => 'idle', 'message' => 'Sin sincronización reciente.', 'step' => 0, 'total' => 0]);
        }

        return response()->json(
            json_decode(file_get_contents($statusFile), true) ?? []
        );
    }

    /**
     * Retorna el historial de sincronizaciones
     */
    public function history()
    {
        $this->autorizar('actions.db_master_sync', 'No tienes permiso para ver el historial de sincronizaciones.');

        try {
            $history = DbMasterSyncHistory::orderBy('created_at', 'DESC')->limit(50)->get();
            return response()->json($history);
        } catch (\Throwable $e) {
            file_put_contents(storage_path('logs/sync_dbmaster_error.log'), $e->getMessage() . PHP_EOL . $e->getTraceAsString());
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Exporta la base maestra a XLS
     */
    public function export(Request $request)
    {
        $this->autorizar('actions.db_master_export', 'No tienes permiso para exportar el maestro.');

        set_time_limit(0);
        ini_set('memory_limit', '512M');

        $filename = 'DB_Master_Articulos_' . now()->format('Y-m-d_His') . '.xls';
        $headers  = [
            'Content-Type'        => 'application/vnd.ms-excel; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ];

        $callback = function () {
            echo "<table>";
            echo "<tr><th>Clave</th><th>Descripción</th></tr>";
            DbMasterArticle::query()->chunk(500, function ($rows) {
                foreach ($rows as $article) {
                    echo "<tr><td>{$article->clave}</td><td>{$article->descripcion}</td></tr>";
                }
            });
            echo "</table>";
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Exporta el catalogo maestro con el mapeo de campos PowerSales aplicado, en CSV.
     * Una sola tabla: columnas de Articulos + Listas de Precios juntas (mismo SKU por fila),
     * usando los nombres de campo PowerSales (SKU, Name, PL_Precio_Lista, etc.) como encabezado.
     *
     * CSV no tiene "tipo de celda" como XLS, asi que para evitar que Excel convierta
     * codigos largos (SKU, ClaveSat, etc.) a notacion cientifica o les recorte ceros a la
     * izquierda, esos valores se envuelven en ="valor" (truco estandar: Excel lo evalua
     * como formula de texto en vez de auto-detectar numero).
     */
    public function exportPowerSales()
    {
        $this->autorizar('actions.db_master_export', 'No tienes permiso para exportar el maestro.');

        set_time_limit(0);
        ini_set('memory_limit', '512M');

        $groups = $this->powerSales->mappingGroups();
        $productCols   = $groups['articulo']['rows']->pluck('ps_field')->all();
        $pricelistCols = $groups['pricelist']['rows']->pluck('ps_field')->all();
        $allCols       = array_merge($productCols, $pricelistCols);

        // Solo estos campos son montos/cantidades reales. Todo lo demas (SKU, ProductCode,
        // ClaveSat, CategoryId, etc.) se fuerza a texto aunque sean solo digitos.
        $numericFields = [
            'Cost', 'UnitsPerBox', 'CasePerPallet', 'ConversionFactor', 'LoyaltyPct',
            'PL_Precio_Lista', 'PL_Precio_Venta', 'PL_Precio_Especial', 'PL_Precio4',
        ];

        $filename = 'DB_Master_PowerSales_' . now()->format('Y-m-d_His') . '.csv';
        $responseHeaders = [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ];

        $formatCell = function ($value, string $col) use ($numericFields) {
            if ($value === null || $value === '') {
                return '';
            }
            $isForcedNumeric = in_array($col, $numericFields, true) && is_numeric($value);
            if (!$isForcedNumeric && is_numeric($value)) {
                // Codigo que parece numero (SKU, ClaveSat, etc.): forzar texto en Excel.
                return '="' . str_replace('"', '""', (string) $value) . '"';
            }
            return $value;
        };

        $callback = function () use ($allCols, $productCols, $pricelistCols, $formatCell) {
            $out = fopen('php://output', 'w');
            fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF)); // BOM UTF-8 para Excel

            fputcsv($out, $allCols);

            DbMasterArticle::query()->orderBy('clave')->chunk(500, function ($rows) use ($out, $allCols, $productCols, $pricelistCols, $formatCell) {
                foreach ($rows as $article) {
                    $branchData = ArticuloFieldMap::toBranchFormat($article->toArray());
                    $payload    = array_merge(
                        $this->powerSales->buildArticuloPayload($branchData),
                        $this->powerSales->buildPriceListPayload($branchData)
                    );

                    $line = [];
                    foreach ($allCols as $col) {
                        $line[] = $formatCell($payload[$col] ?? null, $col);
                    }
                    fputcsv($out, $line);
                }
            });

            fclose($out);
        };

        return response()->stream($callback, 200, $responseHeaders);
    }
}
