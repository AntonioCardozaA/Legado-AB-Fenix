<?php

namespace App\Http\Controllers;

use App\Models\AnalisisLavadora;
use App\Models\Linea;
use App\Models\Componente;
use App\Models\LavadoraCostEntry;
use App\Models\MttrIndicador;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Exports\AnalisisComponentesExport;
use App\Exports\AnalisisLavadoraExport;
use App\Jobs\SendLavadoraDamageWhatsApp;
use App\Services\AnalysisDeletionLogger;
use App\Services\ImageEvidenceOptimizer;
use App\Services\LavadoraCostSyncService;
use App\Services\LavadoraRevisionGeneralService;
use App\Services\LavadoraRevisionPeriodicityService;
use App\Services\Maintenance\WasherMaintenanceOrchestrator;
use App\Support\LavadoraCatalog;
use Maatwebsite\Excel\Facades\Excel;
use Barryvdh\DomPDF\Facade\Pdf;
use Throwable;

class AnalisisLavadoraController extends Controller
{
    private const EVIDENCIA_FOTOS_DISK = 'public';
    private const EVIDENCIA_FOTOS_PATH = 'analisis-evidencias';
    private const CORRECCION_EVIDENCIAS_PATH = 'analisis-correcciones';

    /**
     * LISTADO + FILTROS
     */
public function index(Request $request)
{
    $lineaPorDefecto = Linea::where('activo', true)
        ->where('nombre', 'L-04')
        ->first();
    $lineaSolicitada = $request->input('linea_id');
    $lineaId = filled($lineaSolicitada) && $lineaSolicitada !== 'todas'
        ? (int) $lineaSolicitada
        : $lineaPorDefecto?->id;
    $lineaSeleccionada = $lineaId
        ? Linea::where('activo', true)->find($lineaId)
        : null;
    $lineaId = $lineaSeleccionada?->id ?? $lineaPorDefecto?->id;

    if ($lineaId) {
        $request->merge(['linea_id' => $lineaId]);
    }

    $query = AnalisisLavadora::ultimosPorComponente($lineaId ? [$lineaId] : null)
        ->with(['linea', 'componente', 'usuario', 'usuarioCorreccion'])
        ->ordenVigente();

    // FILTROS
    if ($lineaId) {
        $query->where('linea_id', $lineaId);
    }

    // Filtro por nombre de línea (desde el componente detail)
    if ($request->filled('linea_nombre')) {
        $query->whereHas('linea', function ($q) use ($request) {
            $q->where('nombre', $request->linea_nombre);
        });
    }

    // Filtro por nombre de componente (desde el componente detail)
    if ($request->filled('componente') && !$request->filled('componente_id')) {
        $query->whereHas('componente', function ($q) use ($request) {
            $q->where('nombre', 'like', '%' . $request->componente . '%');
        });
    }

    if ($request->filled('componente_id')) {
        $this->aplicarFiltroComponenteCodigo($query, $request->componente_id);
    }

    if ($request->filled('reductor')) {
        $this->aplicarFiltroReductor($query, $request->reductor);
    }

    if ($request->filled('estado')) {
        $query->estadoOperativo($request->estado);
    }

    if ($request->filled('fecha')) {
        $query->whereMonth('fecha_analisis', substr($request->fecha, 5, 2))
              ->whereYear('fecha_analisis', substr($request->fecha, 0, 4));
    }

    $analisis = $query->get();
    
    // Calcular estadísticas basadas en los últimos registros por componente (estado actual)
    $queryEstadisticas = AnalisisLavadora::ultimosPorComponente($lineaId ? [$lineaId] : null)
        ->with(['linea', 'componente', 'usuario', 'usuarioCorreccion']);
    
    // Aplicar los mismos filtros que al listado
    if ($lineaId) {
        $queryEstadisticas->where('linea_id', $lineaId);
    }
    
    if ($request->filled('linea_nombre')) {
        $queryEstadisticas->whereHas('linea', function ($q) use ($request) {
            $q->where('nombre', $request->linea_nombre);
        });
    }
    
    if ($request->filled('componente') && !$request->filled('componente_id')) {
        $queryEstadisticas->whereHas('componente', function ($q) use ($request) {
            $q->where('nombre', 'like', '%' . $request->componente . '%');
        });
    }
    
    if ($request->filled('componente_id')) {
        $this->aplicarFiltroComponenteCodigo($queryEstadisticas, $request->componente_id);
    }
    
    if ($request->filled('reductor')) {
        $this->aplicarFiltroReductor($queryEstadisticas, $request->reductor);
    }
    
    // Para estadísticas, no filtrar por estado ni fecha, ya que queremos el estado actual
    $listadoSinOrden = (clone $query)->reorder();
    $analisisParaEstadisticas = $listadoSinOrden->toSql() === $queryEstadisticas->toSql()
        && $listadoSinOrden->getBindings() === $queryEstadisticas->getBindings()
        ? $analisis
        : $queryEstadisticas->get();
    
    $estadisticas = [
        'total' => $analisisParaEstadisticas->count(),
        'buen_estado' => $analisisParaEstadisticas->filter(fn (AnalisisLavadora $item) => AnalisisLavadora::esEstadoBueno($item->estado_operativo))->count(),
        'requiere_revision' => $analisisParaEstadisticas->filter(fn (AnalisisLavadora $item) => AnalisisLavadora::esEstadoRequiereRevision($item->estado_operativo))->count(),
        'desgaste' => $analisisParaEstadisticas->filter(fn (AnalisisLavadora $item) => AnalisisLavadora::esEstadoDesgaste($item->estado_operativo))->count(),
        'danado_requiere' => $analisisParaEstadisticas->filter(fn (AnalisisLavadora $item) => AnalisisLavadora::esEstadoDanado($item->estado_operativo))->count(),
        'cambiado' => $analisisParaEstadisticas->filter(fn (AnalisisLavadora $item) => AnalisisLavadora::esEstadoCambiado($item->estado_operativo))->count(),
    ];
    $diagramasPorLinea = [
    'L-04' => 'linea4.png',
    'L-05' => 'linea5.png',
    'L-06' => 'linea6.png',
    'L-07' => 'linea7.png',
    'L-08' => 'linea8.png',
    'L-09' => 'linea9.png',
    'L-12' => 'linea12.png',
    'L-13' => 'linea13.png',
    ];
    // Determinar qué líneas mostrar y los reductores
    $lineaSeleccionadaParaDiagrama = $lineaSeleccionada;
    $lineaMostrar = $lineaSeleccionada?->nombre ?? 'L-04';
    $reductoresMostrar = $lineaSeleccionada
        ? $this->getReductoresPorLinea($lineaSeleccionada->nombre)
        : [];
    
    $analisisMonitorDiagrama = collect();

    if ($lineaSeleccionadaParaDiagrama) {
        $monitorQuery = AnalisisLavadora::ultimosPorComponente([$lineaSeleccionadaParaDiagrama->id])
            ->with(['linea', 'componente', 'usuario', 'usuarioCorreccion'])
            ->where('linea_id', $lineaSeleccionadaParaDiagrama->id)
            ->ordenVigente();
        $analisisMonitorDiagrama = $query->toSql() === $monitorQuery->toSql()
            && $query->getBindings() === $monitorQuery->getBindings()
            ? $analisis->map(fn (AnalisisLavadora $item) => clone $item)
            : $monitorQuery->get();
    }

    $this->attachHistorialCountsToCurrentAnalyses($analisis);

    $openAnalysisData = $this->modalPayloadForAnalysisId($request->input('open_analysis_id'));
    $claveMttr = ($lineaSeleccionada ?? $lineaPorDefecto)?->nombre;
    $mostrarMttrLinea = in_array($claveMttr, MttrIndicador::LAVADORAS, true);

    return view('lavadora/analisis-lavadora.index', [
        'analisis' => $analisis,
        'analisisMonitorDiagrama' => $analisisMonitorDiagrama,
        'lineas' => Linea::where('activo', true)->orderBy('nombre')->get(),
        'diagramasPorLinea' => $diagramasPorLinea,
        'componentesPorLinea' => $this->getComponentesPorLinea(),
        'todosComponentes' => $this->getTodosComponentes(),
        'reductores' => $this->getReductoresFiltroGlobal(),
        'reductoresMostrar' => $reductoresMostrar,
        'lineaMostrar' => $lineaMostrar,
        'mostrarMttrLinea' => $mostrarMttrLinea,
        'mttrLinea' => $mostrarMttrLinea
            ? MttrIndicador::where('clave', $claveMttr)->first(['minutos'])?->minutosParaMostrar()
            : null,
        'filtros' => $request->all(),
        'estadisticas' => $estadisticas,
        'openAnalysisData' => $openAnalysisData,
        'canDeleteAnalysis' => $request->user()?->canDeleteLavadoraAnalysis() ?? false,
        'canCloseLavadoraDamage' => $request->user()?->canCloseLavadoraDamage() ?? false,
    ]);
}

    private function attachHistorialCountsToCurrentAnalyses($analisis): void
    {
        if ($analisis->isEmpty()) {
            return;
        }

        $identidades = $analisis
            ->map(function (AnalisisLavadora $item): array {
                $codigoBase = AnalisisLavadora::codigoBaseComponente($item->componente?->codigo);
                $incluyeAmbosLados = $this->componenteTieneHistorialPorLado($codigoBase);
                $lado = $incluyeAmbosLados ? null : $item->lado;

                return [
                    'linea_id' => $item->linea_id,
                    'codigo_base' => $codigoBase,
                    'reductor' => $item->reductor,
                    'lado' => $lado,
                    'incluye_ambos_lados' => $incluyeAmbosLados,
                    'key' => $this->historialIdentityKey(
                        $item->linea_id,
                        $codigoBase,
                        $item->reductor,
                        $lado
                    ),
                ];
            })
            ->unique('key')
            ->values();

        $identityKeys = $identidades->pluck('key')->flip();

        $historiales = AnalisisLavadora::query()
            ->with('componente:id,codigo')
            ->select('id', 'linea_id', 'componente_id', 'reductor', 'lado')
            ->where(function ($query) use ($identidades): void {
                foreach ($identidades as $identidad) {
                    $query->orWhere(function ($subQuery) use ($identidad): void {
                        $subQuery->where('linea_id', $identidad['linea_id'])
                            ->where('reductor', $identidad['reductor']);

                        if ($identidad['incluye_ambos_lados'] ?? false) {
                            return;
                        }

                        if (blank($identidad['lado'])) {
                            $subQuery->where(function ($ladoQuery): void {
                                $ladoQuery->whereNull('lado')->orWhere('lado', '');
                            });
                        } else {
                            $subQuery->where('lado', $identidad['lado']);
                        }
                    });
                }
            })
            ->get()
            ->reduce(function (array $counts, AnalisisLavadora $item) use ($identityKeys): array {
                $key = $this->historialIdentityKey(
                    $item->linea_id,
                    AnalisisLavadora::codigoBaseComponente($item->componente?->codigo),
                    $item->reductor,
                    $this->componenteTieneHistorialPorLado(AnalisisLavadora::codigoBaseComponente($item->componente?->codigo))
                        ? null
                        : $item->lado
                );

                if (!isset($identityKeys[$key])) {
                    return $counts;
                }

                $counts[$key] = ($counts[$key] ?? 0) + 1;

                return $counts;
            }, []);

        $analisis->each(function (AnalisisLavadora $item) use ($historiales): void {
            $codigoBase = AnalisisLavadora::codigoBaseComponente($item->componente?->codigo);
            $key = $this->historialIdentityKey(
                $item->linea_id,
                $codigoBase,
                $item->reductor,
                $this->componenteTieneHistorialPorLado($codigoBase) ? null : $item->lado
            );
            $item->setAttribute('total_historial', $historiales[$key] ?? 1);
        });
    }

    private function historialIdentityKey($lineaId, $codigoBase, $reductor, $lado): string
    {
        return implode('|', [
            $lineaId ?? '',
            $codigoBase ?? '',
            $reductor ?? '',
            $lado ?: '',
        ]);
    }

    private function componenteTieneHistorialPorLado(?string $codigoBase): bool
    {
        return in_array(
            strtoupper(trim((string) $codigoBase)),
            LavadoraRevisionPeriodicityService::COMPONENTES_CON_LADO,
            true
        );
    }

    private function resolverCodigoBaseFiltroComponente(?string $componenteId): string
    {
        $componenteId = trim((string) $componenteId);

        if ($componenteId === '') {
            return '';
        }

        if (ctype_digit($componenteId)) {
            $codigo = Componente::query()
                ->whereKey((int) $componenteId)
                ->value('codigo');

            if ($codigo) {
                return $this->normalizarCodigoComponenteLavadora($codigo);
            }
        }

        return $this->normalizarCodigoComponenteLavadora($componenteId);
    }

    private function historialSecciones($analisis, bool $separarPorLado)
    {
        $registros = collect($analisis)->values();

        if (!$separarPorLado) {
            return collect([[
                'key' => 'GENERAL',
                'titulo' => null,
                'subtitulo' => null,
                'icono' => null,
                'registros' => $registros,
                'total' => $registros->count(),
            ]]);
        }

        $secciones = [
            'VAPOR' => [
                'titulo' => 'Lado Vapor',
                'subtitulo' => 'Historial capturado para el lado vapor.',
                'icono' => 'fa-cloud',
            ],
            'PASILLO' => [
                'titulo' => 'Lado Pasillo',
                'subtitulo' => 'Historial capturado para el lado pasillo.',
                'icono' => 'fa-walking',
            ],
            'SIN_LADO' => [
                'titulo' => 'Sin lado registrado',
                'subtitulo' => 'Registros anteriores sin lado asignado.',
                'icono' => 'fa-question-circle',
            ],
        ];

        return collect($secciones)
            ->map(function (array $seccion, string $lado) use ($registros): array {
                $items = $registros
                    ->filter(function (AnalisisLavadora $item) use ($lado): bool {
                        $ladoRegistro = strtoupper(trim((string) $item->lado));

                        return $lado === 'SIN_LADO'
                            ? $ladoRegistro === ''
                            : $ladoRegistro === $lado;
                    })
                    ->values();

                return array_merge($seccion, [
                    'key' => $lado,
                    'registros' => $items,
                    'total' => $items->count(),
                ]);
            })
            ->filter(fn (array $seccion): bool => $seccion['total'] > 0)
            ->values();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function modalPayloadForAnalysisId(mixed $id): ?array
    {
        if (blank($id)) {
            return null;
        }

        $registro = AnalisisLavadora::with(['linea', 'componente', 'usuario', 'usuarioCorreccion'])
            ->find($id);

        if (!$registro) {
            return null;
        }

        $imagenes = $registro->evidencia_fotos ?? ($registro->fotos ?? []);

        if (is_string($imagenes)) {
            $imagenes = json_decode($imagenes, true) ?? [];
        }

        if (!is_array($imagenes)) {
            $imagenes = [];
        }

        $codigoBaseRegistro = AnalisisLavadora::codigoBaseComponente($registro->componente?->codigo);
        $totalHistorialQuery = AnalisisLavadora::query()
            ->where('linea_id', $registro->linea_id)
            ->where('reductor', $registro->reductor);

        $this->aplicarFiltroComponenteCodigo($totalHistorialQuery, $codigoBaseRegistro);
        $totalHistorial = $totalHistorialQuery->count();

        $canDeleteAnalysis = auth()->user()?->canDeleteLavadoraAnalysis() ?? false;
        $canCloseLavadoraDamage = auth()->user()?->canCloseLavadoraDamage() ?? false;
        $canAccessLavadoraCosts = auth()->user()?->canAccessLavadoraCosts() ?? false;
        $estadoOperativo = $registro->estado_operativo;

        return [
            'id' => $registro->id,
            'linea' => $registro->linea->nombre ?? 'Linea no registrada',
            'componente' => LavadoraCatalog::nombreVisibleComponente(
                $registro->componente->nombre ?? 'Componente no registrado',
                $registro->componente->codigo ?? null
            ),
            'componente_codigo' => $registro->componente->codigo ?? $registro->componente_id,
            'reductor' => $registro->reductor,
            'lado' => $registro->lado ?? null,
            'fecha_analisis' => $registro->fecha_analisis ? $registro->fecha_analisis->format('d/m/Y') : '',
            'numero_orden' => $registro->numero_orden,
            'estado' => $registro->estado ?? 'Buen estado',
            'estado_operativo' => $estadoOperativo,
            'estado_operativo_label' => $registro->estado_operativo_label,
            'can_show_correction_actions' => $canCloseLavadoraDamage && AnalisisLavadora::requiereCierreAdministrativo($estadoOperativo),
            'usuario_nombre' => $registro->usuario?->name ?? 'Usuario no registrado',
            'actividad' => $registro->actividad,
            'imagenes' => $imagenes,
            'color' => $this->analysisCellColor($estadoOperativo),
            'created_at' => $registro->created_at ? $registro->created_at->format('d/m/Y H:i') : '',
            'updated_at' => $registro->updated_at ? $registro->updated_at->format('d/m/Y H:i') : '',
            'is_new' => $registro->created_at ? $registro->created_at->gt(now()->subDays(3)) : false,
            'total_historial' => $totalHistorial,
            'estado_correccion' => $canCloseLavadoraDamage ? $registro->estado_correccion : null,
            'estado_correccion_label' => $canCloseLavadoraDamage ? $registro->estado_correccion_label : null,
            'fecha_correccion' => $canCloseLavadoraDamage ? $registro->fecha_correccion?->format('Y-m-d\TH:i') : null,
            'fecha_correccion_humana' => $canCloseLavadoraDamage ? $registro->fecha_correccion?->format('d/m/Y H:i') : null,
            'corregido_por_nombre' => $canCloseLavadoraDamage ? $registro->usuarioCorreccion?->name : null,
            'observaciones_reparacion' => $canCloseLavadoraDamage ? $registro->observaciones_reparacion : null,
            'evidencias_reparacion' => $canCloseLavadoraDamage ? $registro->evidencias_reparacion : [],
            'tipo_intervencion' => $canCloseLavadoraDamage ? $registro->tipo_intervencion : null,
            'componente_instalado' => $canCloseLavadoraDamage ? $registro->componente_instalado : null,
            'numero_parte' => $canCloseLavadoraDamage ? $registro->numero_parte : null,
            'proveedor' => $canCloseLavadoraDamage ? $registro->proveedor : null,
            'garantia' => $canCloseLavadoraDamage ? $registro->garantia : null,
            'fecha_cambio' => $canCloseLavadoraDamage ? $registro->fecha_cambio?->format('Y-m-d') : null,
            'costo_refacciones' => $canCloseLavadoraDamage ? $registro->costo_refacciones : null,
            'costo_mano_obra' => $canCloseLavadoraDamage ? $registro->costo_mano_obra : null,
            'costo_servicios_externos' => $canCloseLavadoraDamage ? $registro->costo_servicios_externos : null,
            'costo_total_intervencion' => $canCloseLavadoraDamage ? $registro->costo_total_intervencion : null,
            'tiempo_reparacion_horas' => $canCloseLavadoraDamage ? $registro->tiempo_reparacion_horas : null,
            'responsable_trabajo' => $canCloseLavadoraDamage ? $registro->responsable_trabajo : null,
            'comentarios_costos' => $canCloseLavadoraDamage ? $registro->comentarios_costos : null,
            'can_close_damage' => $canCloseLavadoraDamage,
            'edit_url' => route('analisis-lavadora.edit', ['analisislavadora' => $registro->id], false),
            'costs_url' => $canAccessLavadoraCosts ? route('analisis-lavadora.costos.manage', ['analisislavadora' => $registro->id], false) : null,
            'correction_url' => $canCloseLavadoraDamage ? route('analisis-lavadora.correccion.update', ['analisislavadora' => $registro->id], false) : null,
            'delete_url' => $canDeleteAnalysis ? route('analisis-lavadora.destroy', ['analisislavadora' => $registro->id], false) : null,
            'historial_url' => route('analisis-lavadora.historial', [
                'linea_id' => $registro->linea_id,
                'componente_id' => $codigoBaseRegistro ?: $registro->componente_id,
                'reductor' => $registro->reductor,
            ], false),
        ];
    }

    private function analysisCellColor(?string $estado): string
    {
        if (AnalisisLavadora::esEstadoCambiado($estado)) {
            return 'cell-changed';
        }

        if (AnalisisLavadora::esEstadoDanado($estado)) {
            return 'cell-danger';
        }

        if (AnalisisLavadora::esEstadoRequiereRevision($estado)) {
            return 'cell-review';
        }

        if (AnalisisLavadora::esEstadoDesgaste($estado)) {
            return 'cell-warning';
        }

        return 'cell-ok';
    }

    /**
     * Aplica el filtro por codigo base aunque el componente tenga prefijos o sufijos.
     */
    private function aplicarFiltroComponenteCodigo($query, ?string $codigoBase): void
    {
        $codigoBase = strtoupper(trim((string) $codigoBase));

        if ($codigoBase === '') {
            return;
        }

        $componenteIds = $this->resolverComponenteIdsPorCodigoBase($codigoBase);

        if ($componenteIds->isNotEmpty()) {
            $query->whereIn('componente_id', $componenteIds->all());

            return;
        }

        $query->whereHas('componente', function ($q) use ($codigoBase) {
            $q->where('codigo', $codigoBase)
                ->orWhere('codigo', 'like', '%_' . $codigoBase);
        });
    }

    private function aplicarFiltroReductor($query, mixed $reductor): void
    {
        $reductorNormalizado = LavadoraCatalog::normalizarReductor((string) $reductor);

        if ($reductorNormalizado) {
            $query->where('reductor', $reductorNormalizado);

            return;
        }

        $reductor = trim((string) $reductor);

        if ($reductor !== '') {
            $query->where('reductor', 'like', '%' . $reductor . '%');
        }
    }

    private function resolverComponenteIdsPorCodigoBase(string $codigoBase)
    {
        return Componente::query()
            ->select('id', 'codigo')
            ->get()
            ->filter(function (Componente $componente) use ($codigoBase) {
                return $this->normalizarCodigoComponenteLavadora($componente->codigo) === $codigoBase;
            })
            ->pluck('id')
            ->values();
    }

    private function normalizarCodigoComponenteLavadora(?string $codigo): string
    {
        return AnalisisLavadora::codigoBaseComponente($codigo);
    }

    /**
     * Obtener componentes organizados por linea para la tabla.
     */
    private function getComponentesPorLinea(): array
    {
        return LavadoraCatalog::componentesPorLinea();
    }
    /**
     * Obtener todos los componentes posibles para el filtro.
     */
    private function getTodosComponentes(): array
    {
        return LavadoraCatalog::todosComponentes();
    }
/**
     * Obtener todos los reductores posibles para una línea específica
     */
    private function getReductoresPorLinea(string $lineaNombre): array
    {
        return LavadoraCatalog::reductoresPorLinea($lineaNombre);
    }
/**
     * SELECCIONAR LÍNEA (LAVADORA)
     */
    public function selectLinea()
    {
        $lineas = Linea::whereIn('nombre', LavadoraCatalog::lineas())->get();

        return view('lavadora/analisis-lavadora.select-linea', compact('lineas'));
    }

    /**
     * CREAR ANÁLISIS CON LÍNEA
     */
    public function createWithLinea($lineaId)
    {
        $linea = Linea::findOrFail($lineaId);

        // Obtener componentes disponibles para esta línea
        $componentesPorLinea = $this->getComponentesPorLinea();
        $componentesDisponibles = $componentesPorLinea[$linea->nombre] ?? [];

        // Obtener reductores únicos para esta línea
        $reductores = $this->getReductoresDisponiblesPorLinea($linea);

        return view('lavadora/analisis-lavadora.create', compact(
            'linea',
            'componentesDisponibles',
            'reductores'
        ));
    }

    public function createRevisionGeneral(Linea $linea, LavadoraRevisionGeneralService $revisionGeneral)
    {
        $this->abortUnlessLavadora($linea);

        return view('lavadora/analisis-lavadora.revision-general', [
            'linea' => $linea,
            'componentesRevisionGeneral' => $revisionGeneral->componentesDisponibles($linea),
            'totalesPorComponente' => $revisionGeneral->totalesPorComponente($linea),
            'totalUbicaciones' => $revisionGeneral->totalUbicaciones($linea),
            'actividadGuias' => LavadoraRevisionGeneralService::ACTIVIDAD_GUIA_BUEN_ESTADO,
            'actividadCatarinas' => LavadoraRevisionGeneralService::ACTIVIDAD_CATARINA_BUEN_ESTADO,
        ]);
    }

    public function storeRevisionGeneral(
        Request $request,
        Linea $linea,
        LavadoraRevisionGeneralService $revisionGeneral
    ): RedirectResponse {
        $this->abortUnlessLavadora($linea);

        $codigosDisponibles = array_keys($revisionGeneral->componentesDisponibles($linea));

        $validated = $request->validate([
            'codigo_base' => ['required', 'string', 'in:' . implode(',', $codigosDisponibles)],
            'fecha_analisis' => ['required', 'date', 'date_format:Y-m-d'],
            'numero_orden' => ['required', 'regex:/^\d{8}$/'],
        ], [
            'codigo_base.required' => 'El tipo de revisión es obligatorio.',
            'codigo_base.in' => 'El tipo de revisión seleccionado no está disponible para esta lavadora.',
            'fecha_analisis.required' => 'La fecha del análisis es obligatoria.',
            'fecha_analisis.date' => 'La fecha del análisis no es válida.',
            'fecha_analisis.date_format' => 'La fecha del análisis debe tener el formato AAAA-MM-DD.',
            'numero_orden.required' => 'El número de orden es obligatorio.',
            'numero_orden.regex' => 'El número de orden debe contener exactamente 8 dígitos numéricos.',
        ]);

        try {
            $resultado = $revisionGeneral->guardarBuenEstadoPorComponente(
                $linea,
                $validated['codigo_base'],
                $validated['fecha_analisis'],
                $validated['numero_orden'],
                $request->user()
            );
        } catch (Throwable $exception) {
            Log::error('Error al guardar revisión general de guías y catarinas.', [
                'linea_id' => $linea->id,
                'error' => $exception->getMessage(),
            ]);

            return back()
                ->withErrors(['error' => 'Error al guardar la revisión general. Intenta nuevamente.'])
                ->withInput();
        }

        $mensajesIa = [];

        foreach ($resultado['analisis'] as $analisis) {
            $mensajeIa = $this->procesarMantenimientoAutomaticoSafely(
                $analisis->fresh(['linea', 'componente', 'costEntries'])
            );

            if ($mensajeIa) {
                $mensajesIa[] = $mensajeIa;
            }
        }

        if ($mensajesIa) {
            session()->flash('warning', collect($mensajesIa)->unique()->implode(' '));
        }

        return redirect()
            ->route('analisis-lavadora.index', ['linea_id' => $linea->id])
            ->with('success', $this->mensajeRevisionGeneral($resultado));
    }

    /**
     * CREAR ANÁLISIS RÁPIDO
     */
    public function createQuick(Request $request)
    {
        // Validar que los parámetros requeridos están presentes
        $request->validate([
            'linea_id'           => 'required|exists:lineas,id',
            'componente_codigo'  => 'required|string',
            'reductor'           => 'required|string',
        ]);

        Log::debug('Abriendo análisis rápido', $request->only(['linea_id', 'componente_codigo', 'reductor']));

        $linea = Linea::findOrFail($request->linea_id);

        if ($redirect = $this->normalizarReductorRequest($request, $linea)) {
            return $redirect;
        }
        
        $componente = Componente::where('codigo', $request->componente_codigo)->first();
        $codigoFormulario = $request->componente_codigo;

        if ($componente && $componente->linea !== $linea->nombre) {
            $codigoFormulario .= '_' . str_replace('-', '_', $linea->nombre);
            $componente = Componente::where('codigo', $codigoFormulario)->first();
        }

        // The validated POST already resolves and creates the contextual component.
        $componente ??= new Componente([
            'codigo' => $codigoFormulario,
            'nombre' => $this->getNombreComponente($request->componente_codigo, $linea->nombre, $request->reductor),
            'reductor' => $request->reductor,
            'ubicacion' => $request->reductor,
            'linea' => $linea->nombre,
            'cantidad_total' => 1,
            'activo' => true,
        ]);

        $analisisRealizados = !$componente->exists ? collect() : AnalisisLavadora::with('usuario')
            ->where('linea_id', $linea->id)
            ->where('componente_id', $componente->id)
            ->where('reductor', $request->reductor)
            ->ordenVigente()
            ->limit(5)
            ->get();

        return view('lavadora/analisis-lavadora.create-quick', [
            'linea'          => $linea,
            'componente'     => $componente,
            'reductor'       => $request->reductor,
            'fecha_sugerida' => $request->fecha ?? now()->toDateString(),
            'redirect_to'    => url()->previous(),
            'analisisRealizados' => $analisisRealizados,
        ]);
    }

    /**
     * GUARDAR ANÁLISIS (NORMAL + RÁPIDO)
     */
    public function store(Request $request)
{
    Log::debug('Iniciando análisis de lavadora', $request->only(['linea_id', 'componente_id', 'componente_codigo', 'reductor']));

    /**
     * ===============================
     * 1️⃣ VALIDACIÓN
     * ===============================
     */
    $validator = Validator::make($request->all(), [
        'linea_id'          => 'required|exists:lineas,id',
        'componente_codigo' => 'nullable|string',
        'componente_id'     => 'nullable|exists:componentes,id',
        'reductor'          => 'required|string|max:255',
        'fecha_analisis'    => 'required|date',
        'numero_orden'      => ['nullable', 'regex:/^\d{8}$/'],
        'estado'            => 'required|string|in:' . implode(',', AnalisisLavadora::ESTADOS),
        'actividad'         => 'required|string',
        'evidencia_fotos'   => 'nullable|array',
        'evidencia_fotos.*' => $this->evidenciaFotoRules(),
        'redirect_to'       => 'nullable|string',
        'lado'               => 'nullable|string|in:VAPOR,PASILLO',
    ], [
        'numero_orden.regex' => 'El numero de orden debe contener exactamente 8 digitos numericos.',
    ]);

    if ($validator->fails()) {
        Log::error('Errores de validación', $validator->errors()->toArray());
        return back()->withErrors($validator)->withInput();
    }

    // Debe venir al menos un componente
    if (!$request->filled('componente_codigo') && !$request->filled('componente_id')) {
        return back()->withErrors([
            'componente_codigo' => 'Debe especificar un componente'
        ])->withInput();
    }

    /**
     * ===============================
     * 2️⃣ LÍNEA
     * ===============================
     */
    $linea = Linea::findOrFail($request->linea_id);

    if ($redirect = $this->normalizarReductorRequest($request, $linea)) {
        return $redirect;
    }


    $componente = null;

    /**
     * ===============================
     * 3️⃣ DETERMINAR COMPONENTE
     * ===============================
     */

    // 🔹 CASO A: CREATE RÁPIDO (componente_codigo)
    if ($request->filled('componente_codigo')) {

        $codigoBase = trim($request->componente_codigo);

// Convertir L-04 → L04
$lineaFormateada = str_replace('-', '', $linea->nombre);

// Convertir "Reductor 1" → reductor_1
$reductorFormateado = strtolower(str_replace(' ', '_', $request->reductor));

$codigoLinea = $lineaFormateada . '_' . $reductorFormateado . '_' . $codigoBase;

$componente = Componente::firstOrCreate(
    ['codigo' => $codigoLinea],
    [
        'nombre'          => $this->getNombreComponente($codigoBase, $linea->nombre, $request->reductor),
        'reductor'        => $request->reductor,
        'ubicacion'       => $request->reductor,
        'linea'           => $linea->nombre,
        'cantidad_total'  => 1,
        'activo'          => true,
    ]
);

    }

    // 🔹 CASO B: CREATE NORMAL (componente_id)
    if ($request->filled('componente_id')) {

        $componente = Componente::findOrFail($request->componente_id);

        if ($componente->linea !== $linea->nombre) {
            return back()->withErrors([
                'componente_id' => 'El componente no pertenece a esta línea'
            ])->withInput();
        }

    }

    $codigoBaseComponente = AnalisisLavadora::codigoBaseComponente($componente->codigo);
    if (
        in_array($codigoBaseComponente, LavadoraRevisionPeriodicityService::COMPONENTES_CON_LADO, true)
        && !$request->filled('lado')
    ) {
        return back()->withErrors([
            'lado' => 'Debe seleccionar el lado Vapor o Pasillo para este componente.',
        ])->withInput();
    }

    /**
     * ===============================
     * 4️⃣ CREAR ANÁLISIS
     * ===============================
     */
    $numeroOrden = $request->filled('numero_orden')
        ? trim((string) $request->input('numero_orden'))
        : null;

    try {
        $analisis = AnalisisLavadora::create([
            'linea_id'       => $linea->id,
            'componente_id'  => $componente->id,
            'reductor'       => $request->reductor,
            'fecha_analisis' => $request->fecha_analisis,
            'numero_orden'   => $numeroOrden,
            'estado'         => $request->estado,
            'actividad'      => $request->actividad,
            'lado'           => $request->lado ?? null,
            'usuario_id'     => $request->user()?->id,
        ]);
        if ($request->filled('lado')) {
            $data['lado'] = $request->lado;
        }
        Log::info('Análisis creado', ['id' => $analisis->id]);
        // 🚨 ENVIAR WHATSAPP PARA CUALQUIER ESTADO QUE REQUIERA ATENCIÓN
        if (AnalisisLavadora::requiereCierreAdministrativo($request->estado)) {
            $numeroOrdenTexto = $numeroOrden ?: 'Sin orden';

            $mensaje = "🚨 *ALERTA DE COMPONENTE - {$analisis->estado}* 🚨\n\n"
                . "🔧 Línea: {$linea->nombre}\n"
                . "⚙️ Componente: " . LavadoraCatalog::nombreVisibleComponente($componente->nombre, $componente->codigo) . "\n"
                . "📍 Reductor: {$request->reductor}\n"
                . "📅 Fecha: {$request->fecha_analisis}\n"
                . "🧾 Orden: {$numeroOrdenTexto}\n"
                . "📝 Actividad: {$analisis->actividad}\n";

            // Número en formato internacional (México: 521...)
            $numero = "5214981239090"; // numero

            try {
                SendLavadoraDamageWhatsApp::dispatch($numero, $mensaje, [
                    'analisis_id' => $analisis->id,
                    'linea_id' => $linea->id,
                    'componente_id' => $componente->id,
                ])->onQueue((string) config('services.ultramsg.queue', 'default'));

                Log::info('WhatsApp automatico de lavadora encolado', [
                    'analisis_id' => $analisis->id,
                    'linea_id' => $linea->id,
                    'componente_id' => $componente->id,
                ]);
            } catch (\Exception $e) {
                Log::error('Error al encolar WhatsApp automatico de lavadora', [
                    'analisis_id' => $analisis->id,
                    'error' => $e->getMessage()
                ]);
            }
        }
    } catch (\Exception $e) {
        Log::error('Error al crear análisis', [
            'error' => $e->getMessage()
        ]);

        return back()->withErrors([
            'error' => 'Error al guardar el análisis'
        ])->withInput();
    }

    /**
     * ===============================
     * 5️⃣ GUARDAR EVIDENCIAS
     * ===============================
     */
    if ($request->hasFile('evidencia_fotos')) {
        $fotos = $this->guardarEvidenciasFotograficas($request->file('evidencia_fotos', []));

        $analisis->update([
            'evidencia_fotos' => $fotos,
        ]);
    }

    $analisis = $analisis->fresh(['linea', 'componente', 'costEntries']);

    app(LavadoraCostSyncService::class)->syncForAnalysis($analisis);
    $mensajeIa = $this->procesarMantenimientoAutomaticoSafely(
        $analisis->fresh(['linea', 'componente', 'costEntries'])
    );

    /**
     * ==================
     * 6️⃣ REDIRECCIÓN 
     * ==================
     */
    if ($mensajeIa) {
        session()->flash('warning', $mensajeIa);
    }

    if ($request->filled('redirect_to')) {
        $redirectTo = $request->redirect_to;

        if (str_contains($redirectTo, route('analisis-lavadora.create-quick', [], false))) {
            $redirectTo = route('analisis-lavadora.index', ['linea_id' => $linea->id]);
        }

        return redirect($redirectTo)
            ->with('success', 'Análisis rápido registrado correctamente.');
    }

    return redirect()
    ->route('analisis-lavadora.index', [
        'linea_id' => $linea->id
    ])
    ->with('success', 'Análisis registrado correctamente.');

}


    /**
     * Helper para obtener el nombre del componente
     */
    private function getNombreComponente($codigo, ?string $lineaNombre = null, ?string $reductor = null)
    {
        return LavadoraCatalog::nombreComponenteParaLinea($lineaNombre, $reductor, (string) $codigo);
    }

    private function abortUnlessLavadora(Linea $linea): void
    {
        abort_unless(in_array($linea->nombre, LavadoraCatalog::LINEAS, true), 404);
    }

    private function mensajeRevisionGeneral(array $resultado): string
    {
        $componente = $resultado['componente'] ?? null;
        $encabezado = $componente
            ? sprintf('Revisión general de %s completada.', $componente)
            : 'Revisión general completada.';

        $mensaje = sprintf(
            '%s %d componentes registrados en BUEN ESTADO y %d componentes omitidos por tener una revisión vigente con otro estado.',
            $encabezado,
            (int) ($resultado['creados'] ?? 0),
            (int) ($resultado['omitidos'] ?? 0)
        );

        if ((int) ($resultado['duplicados'] ?? 0) > 0) {
            $mensaje .= sprintf(
                ' %d registros duplicados exactos no se repitieron.',
                (int) $resultado['duplicados']
            );
        }

        return $mensaje;
    }

    private function getReductoresDisponiblesPorLinea(Linea $linea)
    {
        $reductoresBase = collect($this->getReductoresPorLinea($linea->nombre));

        $reductoresDb = Componente::where('linea', $linea->nombre)
            ->where('activo', true)
            ->whereNotNull('reductor')
            ->select('reductor')
            ->distinct()
            ->orderBy('reductor')
            ->pluck('reductor');

        return $reductoresBase
            ->merge($reductoresDb)
            ->map(fn ($reductor) => LavadoraCatalog::normalizarReductor($reductor))
            ->filter(fn ($reductor) => LavadoraCatalog::reductorValidoParaLinea($linea->nombre, $reductor))
            ->unique()
            ->values();
    }

    private function getReductoresFiltroGlobal()
    {
        $reductoresCatalogo = collect(LavadoraCatalog::REDUCTORES_POR_LINEA)
            ->flatten();

        $reductoresDb = AnalisisLavadora::query()
            ->with('linea:id,nombre')
            ->whereNotNull('reductor')
            ->get(['id', 'linea_id', 'reductor'])
            ->map(function (AnalisisLavadora $analisis) {
                $reductor = LavadoraCatalog::normalizarReductor($analisis->reductor);
                $lineaNombre = $analisis->linea?->nombre;

                return $lineaNombre && LavadoraCatalog::reductorValidoParaLinea($lineaNombre, $reductor)
                    ? $reductor
                    : null;
            });

        return $reductoresCatalogo
            ->merge($reductoresDb)
            ->filter()
            ->unique()
            ->sort()
            ->values();
    }

    private function normalizarReductorRequest(Request $request, Linea $linea)
    {
        $reductor = LavadoraCatalog::normalizarReductor($request->input('reductor'));

        if ($reductor) {
            $request->merge(['reductor' => $reductor]);
        }

        if (!LavadoraCatalog::reductorValidoParaLinea($linea->nombre, $reductor)) {
            $etiqueta = strtolower(LavadoraCatalog::etiquetaReductor($linea->nombre));

            return back()->withErrors([
                'reductor' => "El {$etiqueta} seleccionado no pertenece a {$linea->nombre}.",
            ])->withInput();
        }

        return null;
    }
/**
 * EDITAR ANÁLISIS
 */
public function edit($id)
{
    $analisisComponente = AnalisisLavadora::with(['linea', 'componente', 'usuario', 'cambiosFecha.usuario'])
        ->findOrFail($id);

    $componentes = Componente::where('linea', $analisisComponente->linea->nombre)
        ->where('activo', true)
        ->orderBy('nombre')
        ->get();

    $puedeEditarFechaAnalisis = $this->puedeEditarFechaAnalisis(auth()->user());

    $canDeleteAnalysis = auth()->user()?->canDeleteLavadoraAnalysis() ?? false;

    return view('lavadora/analisis-lavadora.edit', compact(
        'analisisComponente',
        'componentes',
        'puedeEditarFechaAnalisis',
        'canDeleteAnalysis'
    ));
}


public function update(Request $request, $id)
{
    $analisis = AnalisisLavadora::findOrFail($id);
    $fechaAnterior = $analisis->fecha_analisis?->toDateString();

    $validator = Validator::make($request->all(), [
        'fecha_analisis'    => ['required', 'date', 'date_format:Y-m-d'],
        'numero_orden'      => 'nullable|string|max:20',
        'estado'            => 'required|string|in:' . implode(',', AnalisisLavadora::ESTADOS),
        'actividad'         => 'required|string',
        'evidencia_fotos'   => 'nullable|array',
        'evidencia_fotos.*' => $this->evidenciaFotoRules(),
        'eliminar_fotos'    => 'nullable|array',
        'eliminar_fotos.*'  => 'integer',
    ], [
        'fecha_analisis.required' => 'La fecha del analisis es obligatoria.',
        'fecha_analisis.date' => 'La fecha del analisis no es valida.',
        'fecha_analisis.date_format' => 'La fecha del analisis debe tener el formato AAAA-MM-DD.',
    ]);

    if ($validator->fails()) {
        return back()->withErrors($validator)->withInput();
    }

    $fechaNueva = Carbon::createFromFormat('Y-m-d', $request->input('fecha_analisis'))->toDateString();
    $fechaFueModificada = $fechaAnterior !== $fechaNueva;
    $puedeEditarFechaAnalisis = $this->puedeEditarFechaAnalisis($request->user());

    if ($fechaFueModificada && !$puedeEditarFechaAnalisis) {
        abort(403, 'No tienes permiso para modificar la fecha del analisis.');
    }

    /* =========================================
       OBTENER FOTOS EXISTENTES
    ========================================= */
    $fotosExistentes = $analisis->evidencia_fotos;

    if (!is_array($fotosExistentes)) {
        $fotosExistentes = json_decode($fotosExistentes, true) ?? [];
    }

    /* =========================================
       ELIMINAR FOTOS MARCADAS
    ========================================= */
    if ($request->filled('eliminar_fotos')) {
        foreach ($request->eliminar_fotos as $index) {

            if (isset($fotosExistentes[$index])) {

                Storage::disk('public')->delete($fotosExistentes[$index]);

                unset($fotosExistentes[$index]);
            }
        }

        $fotosExistentes = array_values($fotosExistentes);
    }

    /* =========================================
       AGREGAR NUEVAS FOTOS
    ========================================= */
    if ($request->hasFile('evidencia_fotos')) {
        $fotosExistentes = array_merge(
            $fotosExistentes,
            $this->guardarEvidenciasFotograficas($request->file('evidencia_fotos', []))
        );
    }

    /* =====================================================
     | ACTUALIZAR REGISTRO
     ===================================================== */
    $numeroOrden = $request->filled('numero_orden')
        ? trim((string) $request->input('numero_orden'))
        : null;

    DB::transaction(function () use ($analisis, $request, $fotosExistentes, $fechaAnterior, $fechaNueva, $fechaFueModificada, $numeroOrden) {
        $analisis->update([
            'componente_id'   => $analisis->componente_id, // Mantener el mismo
            'reductor'        => $analisis->reductor, // Mantener el mismo
            'fecha_analisis'  => $fechaNueva,
            'numero_orden'    => $numeroOrden,
            'estado'          => $request->estado,
            'actividad'       => $request->actividad,
            'evidencia_fotos' => $fotosExistentes,
        ]);

        if ($fechaFueModificada) {
            $analisis->cambiosFecha()->create([
                'usuario_id' => $request->user()?->id,
                'fecha_anterior' => $fechaAnterior,
                'fecha_nueva' => $fechaNueva,
                'fecha_cambio' => now(),
            ]);
        }
    });

    $analisis = $analisis->fresh(['linea', 'componente', 'costEntries']);

    app(LavadoraCostSyncService::class)->syncForAnalysis($analisis);
    $mensajeIa = $this->procesarMantenimientoAutomaticoSafely(
        $analisis->fresh(['linea', 'componente', 'costEntries'])
    );

    /* =====================================================
     | REDIRECCIÓN - CORREGIDA
     ===================================================== */
    if ($mensajeIa) {
        session()->flash('warning', $mensajeIa);
    }

    $redirectUrl = $request->input('redirect_to') ?? route('analisis-lavadora.index');
    
    return redirect($redirectUrl)
        ->with('success', 'Análisis actualizado correctamente.');
}

public function updateCorrectionStatus(Request $request, AnalisisLavadora $analisislavadora): RedirectResponse
{
    abort_unless($request->user()?->canCloseLavadoraDamage(), 403, 'No tienes permiso para cerrar danos de lavadora.');

    $validated = $request->validate([
        'estado_correccion' => 'required|string|in:' . implode(',', AnalisisLavadora::ESTADOS_CORRECCION),
    ]);

    $estadoCorreccion = $validated['estado_correccion'];
    $cerrado = $estadoCorreccion !== AnalisisLavadora::CORRECCION_PENDIENTE;
    $now = now();

    $analisislavadora->update([
        'estado_correccion' => $estadoCorreccion,
        'fecha_correccion' => $cerrado ? $now : null,
        'corregido_por' => $cerrado ? $request->user()?->id : null,
        'tipo_intervencion' => match ($estadoCorreccion) {
            AnalisisLavadora::CORRECCION_CORREGIDO => 'Cierre administrativo a buen estado',
            AnalisisLavadora::CORRECCION_COMPONENTE_CAMBIADO => 'Cierre administrativo por componente cambiado',
            default => null,
        },
        'fecha_cambio' => $estadoCorreccion === AnalisisLavadora::CORRECCION_COMPONENTE_CAMBIADO
            ? $now->toDateString()
            : null,
        'componente_instalado' => $estadoCorreccion === AnalisisLavadora::CORRECCION_COMPONENTE_CAMBIADO
            ? ($analisislavadora->componente?->nombre ?? 'Componente cambiado')
            : null,
    ]);

    $this->syncCorrectionCostEntry($analisislavadora->fresh(['linea', 'componente', 'usuarioCorreccion']));

    return back()->with('success', 'Estado de correccion actualizado correctamente.');
}

private function puedeEditarFechaAnalisis(?User $user): bool
{
    return $user?->canEditAnalysisDate() ?? false;
}

private function procesarMantenimientoAutomaticoSafely(AnalisisLavadora $analisis): ?string
{
    try {
        app(WasherMaintenanceOrchestrator::class)->processAnalysis($analisis);

        return null;
    } catch (Throwable $exception) {
        Log::warning('El analisis de lavadora se guardo, pero fallo la automatizacion de mantenimiento.', [
            'analisis_id' => $analisis->id,
            'linea_id' => $analisis->linea_id,
            'componente_id' => $analisis->componente_id,
            'error' => $exception->getMessage(),
        ]);

        return 'La sugerencia IA no pudo generarse en este momento; revisa la configuracion SSL/API.';
    }
}

    /**
     * VER
     */
    public function show(AnalisisLavadora $analisislavadora)
    {
        $analisislavadora->load(['linea', 'componente', 'usuario', 'cambiosFecha.usuario']);

        return view('lavadora/analisis-lavadora.show', [
            'analisislavadora' => $analisislavadora,
            'canDeleteAnalysis' => auth()->user()?->canDeleteLavadoraAnalysis() ?? false,
            'canAccessLavadoraCosts' => auth()->user()?->canAccessLavadoraCosts() ?? false,
        ]);
    }
    
    /**
     * ELIMINAR
     */
    public function destroy(Request $request, AnalisisLavadora $analisislavadora)
    {
        abort_unless($request->user()?->canDeleteLavadoraAnalysis(), 403, 'No tienes permiso para eliminar analisis.');

        $analisislavadora->loadMissing(['linea', 'componente']);

        app(AnalysisDeletionLogger::class)->log($request->user(), $analisislavadora, 'lavadora', 'Analisis Lavadora', [
            'componente' => $analisislavadora->componente?->nombre,
            'componente_codigo' => $analisislavadora->componente?->codigo,
            'reductor' => $analisislavadora->reductor,
            'lado' => $analisislavadora->lado,
            'estado' => $analisislavadora->estado,
            'numero_orden' => $analisislavadora->numero_orden,
            'fecha_analisis' => $analisislavadora->fecha_analisis?->toDateString(),
        ]);

        $fotos = $analisislavadora->evidencia_fotos;
        if (!is_array($fotos)) {
            $fotos = json_decode($fotos ?? '[]', true) ?? [];
        }

        foreach ($fotos as $foto) {
            Storage::disk('public')->delete($foto);

            $rutaPublica = public_path('storage/' . $foto);
            if (file_exists($rutaPublica)) {
                @unlink($rutaPublica);
            }
        }

        $analisislavadora->delete();

        return back()->with('success', 'Análisis eliminado.');
    }

    /**
     * EXPORTAR EXCEL
     */
    public function exportExcel(Request $request)
    {
        return Excel::download(
            new AnalisisLavadoraExport($request),
            'analisis_lavadora.xlsx'
        );
    }

    /**
     * EXPORTAR PDF
     */
    public function exportPdf(Request $request)
    {
        $analisisAgrupados = AnalisisLavadora::with(['linea', 'componente'])
            ->get()
            ->groupBy(fn ($a) => $a->linea->nombre ?? 'Sin línea');

        return Pdf::loadView(
            'analisis-lavadora.export-pdf',
            compact('analisisAgrupados')
        )->setPaper('a4', 'landscape')
         ->download('analisis_lavadora.pdf');
    }

    /**
     * OBTENER COMPONENTES POR LÍNEA (Para AJAX)
     */
    public function getComponentesPorLineaAjax(Request $request)
    {
        $request->validate([
            'linea_id' => 'required|exists:lineas,id'
        ]);

        $linea = Linea::findOrFail($request->linea_id);
        
        // Obtener componentes según la línea seleccionada
        $componentesPorLinea = $this->getComponentesPorLinea();
        $componentes = $componentesPorLinea[$linea->nombre] ?? [];

        return response()->json($componentes);
    }

    /**
     * OBTENER REDUCTORES POR LÍNEA (Para AJAX)
     */
    public function getReductoresPorLineaPublic(Request $request)
    {
        $request->validate([
            'linea_id' => 'required|exists:lineas,id'
        ]);

        $linea = Linea::findOrFail($request->linea_id);

        $reductores = $this->getReductoresDisponiblesPorLinea($linea);

        return response()->json($reductores);
    }

    /**
     * ELIMINAR FOTO
     */
    public function deleteFoto(AnalisisLavadora $analisisComponente, $fotoIndex)
    {
        $fotos = $analisisComponente->evidencia_fotos;

        if (!is_array($fotos)) {
            $fotos = json_decode($fotos ?? '[]', true) ?? [];
        }
        
        if (isset($fotos[$fotoIndex])) {
            Storage::disk('public')->delete($fotos[$fotoIndex]);

            $rutaPublica = public_path('storage/' . $fotos[$fotoIndex]);
            if (file_exists($rutaPublica)) {
                @unlink($rutaPublica);
            }

            unset($fotos[$fotoIndex]);
            
            $analisisComponente->update([
                'evidencia_fotos' => array_values($fotos)
            ]);
            
            return back()->with('success', 'Foto eliminada correctamente.');
        }
        
        return back()->with('error', 'Foto no encontrada.');
    }

    private function evidenciaFotoRules(): array
    {
        return [
            'nullable',
            'file',
            'mimetypes:image/jpeg,image/png,image/gif,image/webp,image/bmp,image/x-ms-bmp',
            'extensions:jpg,jpeg,png,gif,webp,bmp',
            'max:' . ImageEvidenceOptimizer::UPLOAD_MAX_KILOBYTES,
        ];
    }

    private function guardarEvidenciasFotograficas(array $archivos): array
    {
        $rutas = [];

        foreach ($archivos as $archivo) {
            if (!$archivo || !$archivo->isValid()) {
                continue;
            }

            $rutas[] = app(ImageEvidenceOptimizer::class)->store($archivo, self::EVIDENCIA_FOTOS_PATH, [
                'base_name' => now()->format('Ymd_His') . '_' . uniqid(),
                'mirror_to_storage' => true,
            ]);
        }

        return $rutas;
    }

    private function guardarEvidenciasCorreccion(array $archivos): array
    {
        $rutas = [];

        foreach ($archivos as $archivo) {
            if (!$archivo || !$archivo->isValid()) {
                continue;
            }

            $extension = strtolower($archivo->getClientOriginalExtension() ?: $archivo->extension() ?: 'jpg');
            $nombreArchivo = now()->format('Ymd_His') . '_' . Str::random(10) . '.' . $extension;
            $rutaPublica = public_path('storage/' . self::CORRECCION_EVIDENCIAS_PATH);

            if (!file_exists($rutaPublica)) {
                mkdir($rutaPublica, 0755, true);
            }

            $archivo->move($rutaPublica, $nombreArchivo);

            $rutaGuardar = self::CORRECCION_EVIDENCIAS_PATH . '/' . $nombreArchivo;
            $rutas[] = $rutaGuardar;

            try {
                $rutaStorage = storage_path('app/public/' . self::CORRECCION_EVIDENCIAS_PATH);

                if (!file_exists($rutaStorage)) {
                    mkdir($rutaStorage, 0755, true);
                }

                $origen = public_path('storage/' . $rutaGuardar);
                $destino = $rutaStorage . '/' . $nombreArchivo;

                if (file_exists($origen) && !file_exists($destino)) {
                    copy($origen, $destino);
                }
            } catch (\Exception $e) {
                Log::warning('No se pudo copiar evidencia de correccion a storage/app/public', [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $rutas;
    }

    private function syncCorrectionCostEntry(AnalisisLavadora $analisis): void
    {
        $syncKey = sha1('cierre_dano|' . $analisis->id);

        if (
            $analisis->estado_correccion === AnalisisLavadora::CORRECCION_PENDIENTE
            || round((float) $analisis->costo_total_intervencion, 2) <= 0
        ) {
            LavadoraCostEntry::query()
                ->where('sync_key', $syncKey)
                ->delete();

            return;
        }

        $analisis->loadMissing(['linea', 'componente', 'usuarioCorreccion']);
        $total = round((float) $analisis->costo_total_intervencion, 2);
        $fechaCosto = $analisis->fecha_correccion?->toDateString()
            ?? $analisis->fecha_cambio?->toDateString()
            ?? now()->toDateString();
        $componentName = $analisis->componente?->nombre
            ?? $analisis->componente_instalado
            ?? 'Componente no identificado';
        $componentCode = AnalisisLavadora::codigoBaseComponente($analisis->componente?->codigo);

        LavadoraCostEntry::query()->updateOrCreate(
            ['sync_key' => $syncKey],
            [
                'linea_id' => $analisis->linea_id,
                'analisis_lavadora_id' => $analisis->id,
                'componente_id' => $analisis->componente_id,
                'catalog_item_id' => null,
                'source_type' => LavadoraCostEntry::SOURCE_DAMAGE_CLOSURE,
                'source_reference' => $analisis->estado_correccion,
                'cost_date' => $fechaCosto,
                'quantity' => 1,
                'unit_cost' => $total,
                'total_cost' => $total,
                'component_snapshot' => $componentName,
                'catalog_name_snapshot' => 'Cierre administrativo de dano',
                'catalog_sku_snapshot' => $analisis->numero_parte,
                'catalog_category_snapshot' => $analisis->tipo_intervencion ?: 'Intervencion',
                'unidad_medida_snapshot' => 'Intervencion',
                'notas' => trim(implode("\n", array_filter([
                    $analisis->observaciones_reparacion,
                    $analisis->comentarios_costos,
                ]))) ?: null,
                'metadata' => [
                    'estado_original' => $analisis->estado,
                    'estado_operativo' => $analisis->estado_operativo,
                    'estado_correccion' => $analisis->estado_correccion,
                    'estado_correccion_label' => $analisis->estado_correccion_label,
                    'tipo_intervencion' => $analisis->tipo_intervencion,
                    'componente_instalado' => $analisis->componente_instalado,
                    'numero_parte' => $analisis->numero_parte,
                    'proveedor' => $analisis->proveedor,
                    'garantia' => $analisis->garantia,
                    'fecha_cambio' => $analisis->fecha_cambio?->toDateString(),
                    'fecha_correccion' => $analisis->fecha_correccion?->toDateTimeString(),
                    'costo_refacciones' => round((float) $analisis->costo_refacciones, 2),
                    'costo_mano_obra' => round((float) $analisis->costo_mano_obra, 2),
                    'costo_servicios_externos' => round((float) $analisis->costo_servicios_externos, 2),
                    'tiempo_reparacion_horas' => $analisis->tiempo_reparacion_horas,
                    'responsable_trabajo' => $analisis->responsable_trabajo,
                    'linea_nombre' => $analisis->linea?->nombre,
                    'component_code' => $componentCode,
                    'closed_by' => $analisis->corregido_por,
                    'closed_by_name' => $analisis->usuarioCorreccion?->name,
                ],
            ]
        );
    }

        public function historial(Request $request)
    {
        $request->validate([
            'linea_id' => 'required|exists:lineas,id',
            'componente_id' => 'required|string',
            'reductor' => 'required|string',
        ]);

        // Construir la consulta
        $query = AnalisisLavadora::with(['linea', 'componente', 'usuario'])
            ->where('linea_id', $request->linea_id)
            ->where('reductor', $request->reductor);

        $this->aplicarFiltroComponenteCodigo($query, $request->componente_id);
        $codigoBaseHistorial = $this->resolverCodigoBaseFiltroComponente($request->componente_id);
        $separarHistorialPorLado = $this->componenteTieneHistorialPorLado($codigoBaseHistorial);

        $query->orderByDesc('fecha_analisis')
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        // Count lightweight metadata using the same legacy evidence/side rules.
        // Full models and relations are loaded only for the visible pages.
        $totalRegistros = 0;
        $conImagenes = 0;
        $counts = [];
        $sideValues = [];
        $evidenceModel = new AnalisisLavadora;
        foreach ((clone $query)->reorder()->withoutEagerLoads()->toBase()->select(['lado', 'evidencia_fotos'])->cursor() as $row) {
            $totalRegistros++;
            $evidenceModel->setRawAttributes(['evidencia_fotos' => $row->evidencia_fotos]);
            $conImagenes += count($evidenceModel->evidencia_fotos ?? []) > 0 ? 1 : 0;
            $side = strtoupper(trim((string) $row->lado));
            $key = !$separarHistorialPorLado ? 'GENERAL' : ($side === '' ? 'SIN_LADO' : $side);
            $counts[$key] = ($counts[$key] ?? 0) + 1;
            $sideValues[$key][serialize($row->lado)] = $row->lado;
        }

        // Reuse the section labels and order; counts come from the full history.
        $sectionSamples = !$separarHistorialPorLado ? collect() : collect(['VAPOR', 'PASILLO', null])
            ->map(fn ($side) => (new AnalisisLavadora)->setRawAttributes(['lado' => $side]));
        $historialSecciones = $this->historialSecciones($sectionSamples, $separarHistorialPorLado)
            ->filter(fn ($section) => ($counts[$section['key']] ?? 0) > 0)
            ->map(function ($section) use ($query, $counts, $sideValues, $separarHistorialPorLado, $request) {
                $key = $section['key'];
                $pageName = $key === 'GENERAL' ? 'page' : strtolower($key) . '_page';
                $perPage = $separarHistorialPorLado ? 25 : 50;
                $page = Paginator::resolveCurrentPage($pageName);
                $pageQuery = clone $query;
                if ($separarHistorialPorLado) {
                    $values = array_values($sideValues[$key]);
                    $pageQuery->where(function ($sideQuery) use ($values, $query) {
                        $nonNull = array_values(array_filter($values, fn ($value) => $value !== null));
                        if ($nonNull !== []) {
                            // MySQL's default collation can equate accented legacy side names.
                            $column = in_array($query->getConnection()->getDriverName(), ['mysql', 'mariadb'], true)
                                ? DB::raw('CAST(lado AS BINARY)') : 'lado';
                            $sideQuery->whereIn($column, $nonNull);
                        }
                        if (in_array(null, $values, true)) {
                            $nonNull === [] ? $sideQuery->whereNull('lado') : $sideQuery->orWhereNull('lado');
                        }
                    });
                }
                $items = $pageQuery->forPage($page, $perPage)->get();
                $paginator = new LengthAwarePaginator($items, $counts[$key], $perPage, $page, [
                    'path' => $request->url(), 'pageName' => $pageName,
                ]);
                $paginator->appends($request->except($pageName));

                return array_merge($section, ['registros' => $items, 'total' => $counts[$key], 'paginador' => $paginator]);
            })->values();
        $analisis = $historialSecciones->flatMap(fn ($section) => $section['registros']);

        return view('lavadora/analisis-lavadora.historial', compact(
            'analisis',
            'codigoBaseHistorial',
            'historialSecciones',
            'separarHistorialPorLado',
            'totalRegistros',
            'conImagenes'
        ));
    }
public function analisis52124 (Request $request)
{
    return redirect()
        ->route('analisis-tendencia-mensual.lavadora.index', $request->only('linea_id'))
        ->with('info', 'El analisis 52-12-4 se calcula automaticamente desde los analisis registrados.');
}
public function historicoRevisados(Request $request)
{
    $lineas = Linea::where('activo', true)
        ->orderBy('nombre')
        ->get();

    $lineasLavadora = $lineas
        ->filter(fn (Linea $linea): bool => in_array($linea->nombre, LavadoraCatalog::LINEAS, true))
        ->values();

    $lineasPasteurizadora = $lineas
        ->filter(fn (Linea $linea): bool => str_starts_with($linea->nombre, 'P-'))
        ->values();

    $lineaSeleccionadaId = $request->input('linea_id', $lineasLavadora->first()->id ?? null);
    $lineaSeleccionada = $lineas->firstWhere('id', $lineaSeleccionadaId);
    $tipoSeleccionado = $request->input('tipo', 'lavadora');

    $estadisticas = $lineaSeleccionada
        ? app(LavadoraRevisionPeriodicityService::class)->estadisticasLinea($lineaSeleccionada)
        : [];

    $totalGeneral = collect($estadisticas)->sum('cantidad_total');
    $revisadoGeneral = collect($estadisticas)->sum('cantidad_revisada');
    $resumen = [
        'total_general' => $totalGeneral,
        'revisado_general' => $revisadoGeneral,
        'porcentaje_general' => $totalGeneral > 0 ? round(($revisadoGeneral / $totalGeneral) * 100, 1) : 0,
    ];

    return view('historico-revisados.index', compact(
        'lineas',
        'lineasLavadora',
        'lineasPasteurizadora',
        'lineaSeleccionada',
        'tipoSeleccionado',
        'estadisticas',
        'resumen'
    ));

    // Obtener todas las líneas activas
    $lineas = Linea::where('activo', true)
        ->orderBy('nombre')
        ->get();
    
    // Separar líneas por tipo (asumimos que líneas con L- son lavadoras, P- son pasteurizadoras)
    $lineasLavadora = $lineas->filter(function($linea) {
        return str_starts_with($linea->nombre, 'L-');
    })->values();
    
    $lineasPasteurizadora = $lineas->filter(function($linea) {
        return str_starts_with($linea->nombre, 'P-');
    })->values();
    
    // Definir los componentes estándar con sus cantidades totales por línea
    $componentesConfig = [
        'SERVO_CHICO' => [
            'nombre' => 'SERVO CHICO',
            'cantidad_total' => 15,
            'icono' => 'servo-chico.png'
        ],
        'SERVO_GRANDE' => [
            'nombre' => 'SERVO GRANDE',
            'cantidad_total' => 15,
            'icono' => 'servo-grande.png'
        ],
        'BUJE_ESPIGA' => [
            'nombre' => 'BUJE BAQUELITA Y ESPIGA',
            'cantidad_total' => 15,
            'icono' => 'buje-espiga.png'
        ],
        'GUI_INF_TANQUE' => [
            'nombre' => 'GUÍA INFERIOR',
            'cantidad_total' => 15,
            'icono' => 'guia-inferior.png'
        ],
        'GUI_INT_TANQUE' => [
            'nombre' => 'GUÍA INTERMEDIA',
            'cantidad_total' => 15,
            'icono' => 'guia-intermedia.png'
        ],
        'GUI_SUP_TANQUE' => [
            'nombre' => 'GUÍA SUPERIOR',
            'cantidad_total' => 15,
            'icono' => 'guia-superior.png'
        ],
        'CATARINAS' => [
            'nombre' => 'CATARINAS',
            'cantidad_total' => 15,
            'icono' => 'catarinas.png'
        ],
        'RV200' => [
            'nombre' => LavadoraCatalog::REDUCTOR_SIN_FIN_CORONA_VISIBLE,
            'cantidad_total' => 15,
            'icono' => 'reductor-rv200.png'
        ],
        'RV200_SIN_FIN' => [
            'nombre' => LavadoraCatalog::REDUCTOR_SIN_FIN_CORONA_VISIBLE,
            'cantidad_total' => 15,
            'icono' => 'reductor-sin-fin.png'
        ],
    ];
    
    // Línea seleccionada (por defecto la primera lavadora)
    $lineaSeleccionadaId = $request->input('linea_id', $lineasLavadora->first()->id ?? null);
    $lineaSeleccionada = $lineas->firstWhere('id', $lineaSeleccionadaId);
    
    // Tipo de máquina seleccionado (lavadora o pasteurizadora)
    $tipoSeleccionado = $request->input('tipo', 'lavadora');
    
    // Obtener componentes según la línea seleccionada
    $componentesPorLinea = $this->getComponentesPorLinea();
    $componentesLinea = $componentesPorLinea[$lineaSeleccionada->nombre] ?? [];
    
    // Calcular cantidad revisada por componente
    $estadisticas = [];
    $totalGeneral = 0;
    $revisadoGeneral = 0;
    
    foreach ($componentesLinea as $codigo => $nombre) {
        // Buscar en la configuración o usar valores por defecto
        $config = $componentesConfig[$codigo] ?? [
            'nombre' => $nombre,
            'cantidad_total' => 15
        ];
        
        // Obtener cantidad total de este componente en la línea
        $cantidadTotal = $config['cantidad_total'];
        
        // Calcular cuántos reductores tienen análisis para este componente
        // Solo considerar el último registro por componente (último análisis)
        $reductoresConAnalisis = AnalisisLavadora::ultimosPorComponente([$lineaSeleccionadaId])
            ->where('linea_id', $lineaSeleccionadaId)
            ->whereHas('componente', function($q) use ($codigo) {
                $q->where('codigo', $codigo);
            })
            ->distinct('reductor')
            ->count('reductor');
        
        // Limitar al máximo posible
        $cantidadRevisada = min($reductoresConAnalisis, $cantidadTotal);
        
        // Calcular porcentaje
        $porcentaje = $cantidadTotal > 0 ? round(($cantidadRevisada / $cantidadTotal) * 100, 1) : 0;
        
        // Determinar color según porcentaje
        if ($porcentaje >= 80) {
            $color = 'success'; // Verde
        } elseif ($porcentaje >= 50) {
            $color = 'info'; // Azul
        } elseif ($porcentaje >= 20) {
            $color = 'warning'; // Amarillo
        } else {
            $color = 'danger'; // Rojo
        }
        
        $estadisticas[$codigo] = [
            'nombre' => $config['nombre'],
            'cantidad_total' => $cantidadTotal,
            'cantidad_revisada' => $cantidadRevisada,
            'porcentaje' => $porcentaje,
            'color' => $color,
            'reductores_detectados' => $reductoresConAnalisis,
            'icono' => $config['icono'] ?? null
        ];
        
        $totalGeneral += $cantidadTotal;
        $revisadoGeneral += $cantidadRevisada;
    }
    
    // Ordenar por nombre
    uasort($estadisticas, function($a, $b) {
        return strcmp($a['nombre'], $b['nombre']);
    });
    
    // Calcular resumen general
    $resumen = [
        'total_general' => $totalGeneral,
        'revisado_general' => $revisadoGeneral,
        'porcentaje_general' => $totalGeneral > 0 ? round(($revisadoGeneral / $totalGeneral) * 100, 1) : 0
    ];
    
    return view('historico-revisados.index', compact(
        'lineas',
        'lineasLavadora',
        'lineasPasteurizadora',
        'lineaSeleccionada',
        'tipoSeleccionado',
        'estadisticas',
        'resumen'
    ));
}
/**
 * Obtener estadísticas de progreso para todas las líneas
 */
public function getEstadisticasProgreso(Request $request)
{
    $lineas = Linea::whereIn('nombre', LavadoraCatalog::lineas())
        ->where('activo', true)
        ->orderBy('nombre')
        ->get();
    
    $componentesPorLinea = $this->getComponentesPorLinea();
    $reductoresPorLineaArray = LavadoraCatalog::REDUCTORES_POR_LINEA;
    
    $estadisticas = [];
    
    foreach ($lineas as $linea) {
        $componentes = $componentesPorLinea[$linea->nombre] ?? [];
        $reductores = $reductoresPorLineaArray[$linea->nombre] ?? [];
        
        $totalCeldas = count($componentes) * count($reductores);
        $celdasConDatos = 0;
        
        $estados = [
            'buen_estado' => 0,
            'requiere_revision' => 0,
            'desgaste' => 0,
            'danado' => 0,
            'cambiado' => 0,
            'sin_datos' => 0
        ];
        
        foreach ($reductores as $reductor) {
            foreach ($componentes as $codigo => $nombre) {
                // Buscar el último análisis para esta combinación
                $analisis = AnalisisLavadora::ultimosPorComponente([$linea->id])
                    ->where('linea_id', $linea->id)
                    ->where('reductor', $reductor)
                    ->whereHas('componente', function($q) use ($codigo) {
                        $q->where('codigo', 'like', '%' . $codigo . '%');
                    })
                    ->ordenVigente()
                    ->first();
                
                if ($analisis) {
                    $celdasConDatos++;
                    $estado = $analisis->estado_operativo;
                    
                    if (AnalisisLavadora::esEstadoCambiado($estado)) {
                        $estados['cambiado']++;
                    } elseif (AnalisisLavadora::esEstadoDanado($estado)) {
                        $estados['danado']++;
                    } elseif (AnalisisLavadora::esEstadoRequiereRevision($estado)) {
                        $estados['requiere_revision']++;
                    } elseif (AnalisisLavadora::esEstadoDesgaste($estado)) {
                        $estados['desgaste']++;
                    } else {
                        $estados['buen_estado']++;
                    }
                } else {
                    $estados['sin_datos']++;
                }
            }
        }
        $porcentajeProgreso = $totalCeldas > 0 ? round(($celdasConDatos / $totalCeldas) * 100, 1) : 0;
        
        $estadisticas[$linea->nombre] = [
            'id' => $linea->id,
            'nombre' => $linea->nombre,
            'total_celdas' => $totalCeldas,
            'celdas_con_datos' => $celdasConDatos,
            'porcentaje' => $porcentajeProgreso,
            'estados' => $estados,
            'componentes' => array_keys($componentes),
            'reductores' => $reductores
        ];
    }
    
    if ($request->ajax()) {
        return response()->json($estadisticas);
    }
    
    return $estadisticas;
}
}
