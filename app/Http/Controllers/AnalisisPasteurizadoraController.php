<?php

namespace App\Http\Controllers;

use App\Models\AnalisisPasteurizadora;
use App\Models\HistoricoRevisados;
use App\Models\Linea;
use App\Services\AnalysisDeletionLogger;
use App\Services\ImageEvidenceOptimizer;
use App\Services\Maintenance\PasteurizadoraMaintenanceOrchestrator;
use App\Services\TendenciaDanosService;
use App\Support\PasteurizadoraNumeracion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Barryvdh\DomPDF\Facade\Pdf;
use Maatwebsite\Excel\Facades\Excel;
use Throwable;

class AnalisisPasteurizadoraController extends Controller
{
    private const EVIDENCIAS_PASTEURIZADORA_DIR = 'analisis-pasteurizadora';

    protected string $areaAnalisis = AnalisisPasteurizadora::AREA_MECANICA;
    protected string $areaLabel = 'Mecánica';
    protected string $routeNamePrefix = 'pasteurizadora.analisis-pasteurizadora';
    protected string $baseUrl = '/pasteurizadora/analisis-pasteurizadora';
    protected string $viewPathPrefix = 'pasteurizadora.analisis-pasteurizadora';
    protected string $historicoViewPath = 'historico-revisados.pasteurizadora.index';
    protected string $dashboardRouteName = 'pasteurizadora.dashboard';
    protected string $tituloAnalisis = 'Análisis de Pasteurizadoras';
    protected string $tituloHistorial = 'Historial de Análisis - Pasteurizadora';
    protected string $tituloHistoricoRevisados = 'Histórico de Revisados - Pasteurizadora';
    protected string $evidenciasDir = self::EVIDENCIAS_PASTEURIZADORA_DIR;

    public function __construct()
    {
        $this->middleware('auth');
        $this->middleware(function ($request, $next) {
            if (!$request->user()?->canAccessPasteurizadoraArea($this->currentArea())) {
                abort(403, 'No tienes permiso para acceder a esta seccion de Pasteurizadora.');
            }

            return $next($request);
        });
    }

    protected function currentArea(): string
    {
        return AnalisisPasteurizadora::normalizarArea($this->areaAnalisis);
    }

    private function isExcentricosCaptureProfile(Request $request): bool
    {
        return $request->user()?->usesPasteurizadoraExcentricosAccessProfile() ?? false;
    }

    private function isLubricadorComponent(mixed $componente): bool
    {
        return is_string($componente)
            && array_key_exists(strtoupper(trim($componente)), AnalisisPasteurizadora::COMPONENTES_LUBRICADOR);
    }

    private function ensureLubricadorComponentForRestrictedProfile(Request $request, mixed $componente): void
    {
        if (!$this->isExcentricosCaptureProfile($request) || $this->isLubricadorComponent($componente)) {
            return;
        }

        abort(403, 'Este acceso solo permite registrar excentricos, anillas, rodajas y pistas de Pasteurizadoras.');
    }

    private function lubricadorIndexParameters(mixed $lineaId, string $componente): array
    {
        return array_merge(
            ['linea_id' => $lineaId],
            $componente !== AnalisisPasteurizadora::COMPONENTE_EXCENTRICOS ? ['componente' => $componente] : [],
        );
    }

    private function pasteurizadoraNombresConfigurados(): array
    {
        return array_keys(AnalisisPasteurizadora::getPasteurizadoresConfiguracion());
    }

    protected function analisisQuery()
    {
        return AnalisisPasteurizadora::queryForArea($this->currentArea());
    }

    protected function routeName(string $name): string
    {
        return $this->routeNamePrefix . '.' . $name;
    }

    protected function viewName(string $name): string
    {
        return $this->viewPathPrefix . '.' . $name;
    }

    protected function sharedViewData(array $data = []): array
    {
        return array_merge($data, [
            'analisisArea' => $this->currentArea(),
            'analisisAreaLabel' => $this->areaLabel,
            'analisisRoutePrefix' => $this->routeNamePrefix,
            'analisisBaseUrl' => $this->baseUrl,
            'analisisDashboardRoute' => $this->dashboardRouteName,
            'analisisTitulo' => $this->tituloAnalisis,
            'historialTitulo' => $this->tituloHistorial,
            'historicoRevisadosTitulo' => $this->tituloHistoricoRevisados,
            'canDeleteAnalysis' => auth()->user()?->canDeletePasteurizadoraAnalysis() ?? false,
            'usesExcentricosCaptureProfile' => auth()->user()?->usesPasteurizadoraExcentricosAccessProfile() ?? false,
        ]);
    }

    protected function renderView(string $name, array $data = [])
    {
        return view($this->viewName($name), $this->sharedViewData($data));
    }

    protected function renderExternalView(string $view, array $data = [])
    {
        return view($view, $this->sharedViewData($data));
    }

    private function positiveIntegerRule(string $message): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($message): void {
            if ($value === null || $value === '') {
                return;
            }

            if (filter_var($value, FILTER_VALIDATE_INT) === false || (int) $value < 1) {
                $fail($message);
            }
        };
    }

    private function zeroOrPositiveIntegerRule(string $message): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($message): void {
            if ($value === null || $value === '') {
                return;
            }

            if (filter_var($value, FILTER_VALIDATE_INT) === false || (int) $value < 0) {
                $fail($message);
            }
        };
    }

    private function maxStringLengthRule(int $maxLength, string $message): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($maxLength, $message): void {
            if ($value === null || $value === '') {
                return;
            }

            if (mb_strlen((string) $value) > $maxLength) {
                $fail($message);
            }
        };
    }

    private function maxUploadedFileKilobytesRule(int $maxKilobytes, string $message): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($maxKilobytes, $message): void {
            if (!$value || !method_exists($value, 'getSize')) {
                return;
            }

            $sizeInKilobytes = (int) ceil(((int) $value->getSize()) / 1024);

            if ($sizeInKilobytes > $maxKilobytes) {
                $fail($message);
            }
        };
    }

    private function getRevisionesDetalladasHistorico($lineas): array
    {
        if ($lineas->isEmpty()) {
            return [];
        }

        return AnalisisPasteurizadora::getComponentesRevisadosDetalladosParaHistorico(
            $lineas->pluck('id')->all(),
            $this->currentArea()
        );
    }

    private function buildHistoricoLinea(Linea $linea, array $revisionesAgrupadas, &$componentesModulos, array &$estadisticas): array
    {
        $componentes = AnalisisPasteurizadora::getComponentesPorLinea($linea->nombre);
        $totalModulos = AnalisisPasteurizadora::getModulosPorLinea($linea->nombre);
        $modulos = [];
        $totalLinea = 0;
        $totalRevisadoLinea = 0;

        for ($modulo = 1; $modulo <= $totalModulos; $modulo++) {
            $niveles = [];
            $moduleTotal = 0;
            $moduleRevisado = 0;
            $moduleSides = [];
            $primerNivel = AnalisisPasteurizadora::NIVELES[0] ?? null;
            $primerLado = AnalisisPasteurizadora::LADOS[0] ?? null;

            foreach (AnalisisPasteurizadora::NIVELES as $nivel) {
                $nivelTotal = 0;
                $nivelRevisado = 0;
                $ladosNivel = [];
                $componentesNivel = [];

                foreach (AnalisisPasteurizadora::LADOS as $lado) {
                    $componentesLado = [];
                    $ladoTotal = 0;
                    $ladoRevisado = 0;

                    foreach ($componentes as $codigo => $compData) {
                        if (
                            AnalisisPasteurizadora::esBrazoTorsion($codigo)
                            && $modulo > AnalisisPasteurizadora::getCantidadBrazosTorsionPorLinea($linea->nombre)
                        ) {
                            continue;
                        }

                        $alcanceRevision = AnalisisPasteurizadora::getAlcanceRevisionPorLineaYComponente($linea->nombre, $codigo);
                        if ($alcanceRevision === AnalisisPasteurizadora::ALCANCE_REVISION_NIVEL) {
                            continue;
                        }

                        $usaModuloCompleto = $alcanceRevision === AnalisisPasteurizadora::ALCANCE_REVISION_MODULO;
                        if ($usaModuloCompleto && ($nivel !== $primerNivel || $lado !== $primerLado)) {
                            continue;
                        }

                        $claveHistorico = $this->buildHistoricoKey(
                            $linea->id,
                            $codigo,
                            $modulo,
                            $usaModuloCompleto ? '' : $nivel,
                            $alcanceRevision === AnalisisPasteurizadora::ALCANCE_REVISION_NIVEL_LADO ? $lado : ''
                        );
                        $total = (int) ($compData['cantidad'] ?? 0);
                        $revisadasLista = $this->getComponentesRevisadosHistorico(
                            $revisionesAgrupadas,
                            $claveHistorico,
                            $total
                        );
                        $revisadas = count($revisadasLista);
                        $porcentaje = $total > 0 ? round(($revisadas / $total) * 100) : 0;
                        $color = $this->getColorClassByPercentage($porcentaje);

                        $estadisticas[$linea->id][$codigo][$modulo][$nivel][$lado] = [
                            'total' => $total,
                            'revisadas' => $revisadas,
                            'revisadas_lista' => $revisadasLista,
                            'porcentaje' => $porcentaje,
                            'color' => $color,
                        ];

                        $componentesModulos->push([
                            'linea_id' => $linea->id,
                            'linea_nombre' => $linea->nombre,
                            'codigo' => $codigo,
                            'nombre' => $compData['nombre'],
                            'modulo' => $modulo,
                            'nivel' => $usaModuloCompleto ? null : $nivel,
                            'lado' => $usaModuloCompleto ? null : $lado,
                            'cantidad_total' => $total,
                        ]);

                        $componentesLado[] = [
                            'codigo' => $codigo,
                            'nombre' => $compData['nombre'],
                            'total' => $total,
                            'revisadas' => $revisadas,
                            'revisadas_lista' => $revisadasLista,
                            'porcentaje' => $porcentaje,
                            'color' => $color,
                            'mostrar_lado' => $alcanceRevision === AnalisisPasteurizadora::ALCANCE_REVISION_NIVEL_LADO,
                            'mostrar_nivel' => $alcanceRevision !== AnalisisPasteurizadora::ALCANCE_REVISION_MODULO,
                        ];

                        $ladoTotal += $total;
                        $ladoRevisado += $revisadas;
                    }

                    $ladoPorcentaje = $ladoTotal > 0 ? round(($ladoRevisado / $ladoTotal) * 100) : 0;

                    $ladosNivel[] = [
                        'key' => $lado,
                        'label' => $lado === 'VAPOR' ? 'Lado vapor' : 'Lado pasillo',
                        'total' => $ladoTotal,
                        'revisado' => $ladoRevisado,
                        'porcentaje' => $ladoPorcentaje,
                        'color' => $this->getColorClassByPercentage($ladoPorcentaje),
                        'componentes' => $componentesLado,
                    ];

                    $nivelTotal += $ladoTotal;
                    $nivelRevisado += $ladoRevisado;
                    $moduleSides[$lado] = [
                        'total' => ($moduleSides[$lado]['total'] ?? 0) + $ladoTotal,
                        'revisado' => ($moduleSides[$lado]['revisado'] ?? 0) + $ladoRevisado,
                    ];
                }

                foreach ($componentes as $codigo => $compData) {
                    if (
                        AnalisisPasteurizadora::esBrazoTorsion($codigo)
                        && $modulo > AnalisisPasteurizadora::getCantidadBrazosTorsionPorLinea($linea->nombre)
                    ) {
                        continue;
                    }

                    $alcanceRevision = AnalisisPasteurizadora::getAlcanceRevisionPorLineaYComponente($linea->nombre, $codigo);
                    if ($alcanceRevision !== AnalisisPasteurizadora::ALCANCE_REVISION_NIVEL) {
                        continue;
                    }

                    $claveHistorico = $this->buildHistoricoKey($linea->id, $codigo, $modulo, $nivel, '');
                    $total = (int) ($compData['cantidad'] ?? 0);
                    $revisadasLista = $this->getComponentesRevisadosHistorico(
                        $revisionesAgrupadas,
                        $claveHistorico,
                        $total
                    );
                    $revisadas = count($revisadasLista);
                    $porcentaje = $total > 0 ? round(($revisadas / $total) * 100) : 0;
                    $color = $this->getColorClassByPercentage($porcentaje);

                    $estadisticas[$linea->id][$codigo][$modulo][$nivel]['SIN_LADO'] = [
                        'total' => $total,
                        'revisadas' => $revisadas,
                        'revisadas_lista' => $revisadasLista,
                        'porcentaje' => $porcentaje,
                        'color' => $color,
                    ];

                    $componentesModulos->push([
                        'linea_id' => $linea->id,
                        'linea_nombre' => $linea->nombre,
                        'codigo' => $codigo,
                        'nombre' => $compData['nombre'],
                        'modulo' => $modulo,
                        'nivel' => $nivel,
                        'lado' => null,
                        'cantidad_total' => $total,
                    ]);

                    $componentesNivel[] = [
                        'codigo' => $codigo,
                        'nombre' => $compData['nombre'],
                        'total' => $total,
                        'revisadas' => $revisadas,
                        'revisadas_lista' => $revisadasLista,
                        'porcentaje' => $porcentaje,
                        'color' => $color,
                        'mostrar_lado' => false,
                        'mostrar_nivel' => true,
                    ];

                    $nivelTotal += $total;
                    $nivelRevisado += $revisadas;
                }

                $nivelPorcentaje = $nivelTotal > 0 ? round(($nivelRevisado / $nivelTotal) * 100) : 0;

                $niveles[] = [
                    'key' => $nivel,
                    'label' => $nivel === 'SUPERIOR' ? 'Nivel superior' : 'Nivel inferior',
                    'total' => $nivelTotal,
                    'revisado' => $nivelRevisado,
                    'porcentaje' => $nivelPorcentaje,
                    'color' => $this->getColorClassByPercentage($nivelPorcentaje),
                    'lados' => $ladosNivel,
                    'componentes_sin_lado' => $componentesNivel,
                ];

                $moduleTotal += $nivelTotal;
                $moduleRevisado += $nivelRevisado;
            }

            $modulePorcentaje = $moduleTotal > 0 ? round(($moduleRevisado / $moduleTotal) * 100) : 0;
            $moduleSides = collect($moduleSides)
                ->map(function ($sideData, $lado) {
                    $porcentaje = $sideData['total'] > 0 ? round(($sideData['revisado'] / $sideData['total']) * 100) : 0;

                    return [
                        'key' => $lado,
                        'label' => $lado === 'VAPOR' ? 'Lado vapor' : 'Lado pasillo',
                        'total' => $sideData['total'],
                        'revisado' => $sideData['revisado'],
                        'porcentaje' => $porcentaje,
                        'color' => $this->getColorClassByPercentage($porcentaje),
                    ];
                })
                ->values()
                ->all();

            $modulos[] = [
                'numero' => $modulo,
                'total' => $moduleTotal,
                'revisado' => $moduleRevisado,
                'porcentaje' => $modulePorcentaje,
                'color' => $this->getColorClassByPercentage($modulePorcentaje),
                'lados' => $moduleSides,
                'niveles' => $niveles,
            ];

            $totalLinea += $moduleTotal;
            $totalRevisadoLinea += $moduleRevisado;
        }

        return [
            'linea_id' => $linea->id,
            'linea_nombre' => $linea->nombre,
            'totales' => [
                'total' => $totalLinea,
                'revisado' => $totalRevisadoLinea,
            ],
            'modulos' => $modulos,
        ];
    }

    private function getComponentesRevisadosHistorico(array $revisionesAgrupadas, string $claveHistorico, int $total): array
    {
        if ($total <= 0) {
            return [];
        }

        return collect($revisionesAgrupadas[$claveHistorico] ?? [])
            ->map(fn ($numero) => (int) $numero)
            ->filter(fn (int $numero) => $numero > 0)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    private function buildHistoricoKey($lineaId, $componente, $modulo, $nivel, $lado): string
    {
        return implode('|', [
            $lineaId,
            strtoupper((string) $componente),
            (int) $modulo,
            strtoupper(trim((string) $nivel)),
            strtoupper(trim((string) $lado)),
        ]);
    }

    private function getColorClassByPercentage(int $porcentaje): string
    {
        if ($porcentaje >= 80) {
            return 'success';
        }

        if ($porcentaje >= 50) {
            return 'info';
        }

        if ($porcentaje >= 20) {
            return 'warning';
        }

        return 'danger';
    }

    // ====================
    // INDEX
    // ====================

    public function index(Request $request)
    {
        $lineasFiltradas = $this->getLineasPasteurizadora()->values();

        $lineaId = $request->get('linea_id');
        $lineaSeleccionada = $lineaId && $lineaId !== 'todas'
            ? $lineasFiltradas->firstWhere('id', (int) $lineaId)
            : $lineasFiltradas->first();
        $lineaId = $lineaSeleccionada?->id;

        $query = $this->analisisQuery()
            ->with(['linea', 'usuario'])
            ->where('resuelto_por_cambio', false);

        if ($lineaId) {
            $query->where('linea_id', $lineaId);
        }

        if ($request->filled('modulo')) {
            $query->where('modulo', $request->modulo);
        }

        if ($request->filled('componente')) {
            $query->where('componente', $request->componente);
        }

        if ($request->filled('fecha')) {
            $query->whereYear('fecha_analisis', substr($request->fecha, 0, 4))
                  ->whereMonth('fecha_analisis', substr($request->fecha, 5, 2));
        }

        if ($request->filled('estado')) {
            $query->where('estado', $request->estado);
        }

        $analisis = $query->latest('fecha_analisis')->get();

        $totalAnalisis = $analisis->count();
        $totalDanados = $analisis->whereIn('estado', AnalisisPasteurizadora::estadosDanado())->count();
        $totalCambiados = $analisis->where('estado', AnalisisPasteurizadora::ESTADO_CAMBIADO)->count();
        $totalRequiereRevision = $analisis->where('estado', AnalisisPasteurizadora::ESTADO_REQUIERE_REVISION)->count();

        $mostrarTodas = false;

        $seguimientoPasteurizadora = $this->buildSeguimientoPasteurizadora($lineasFiltradas);
        $openAnalysisData = $this->modalPayloadForAnalysisId($request->input('open_analysis_id'));

        return $this->renderView('index', compact(
            'analisis', 'lineasFiltradas', 'totalAnalisis', 'totalDanados', 'totalCambiados',
            'totalRequiereRevision', 'lineaSeleccionada', 'mostrarTodas', 'seguimientoPasteurizadora',
            'openAnalysisData'
        ));
    }

    public function excentricosIndex(Request $request)
    {
        $lineas = $this->getLineasPasteurizadora();
        $lineaSeleccionada = $request->filled('linea_id')
            ? $lineas->firstWhere('id', (int) $request->linea_id)
            : $lineas->first();
        $lineaSeleccionada ??= $lineas->first();
        $lineasVisibles = $lineaSeleccionada ? collect([$lineaSeleccionada]) : collect();
        $lineaIds = $lineasVisibles->pluck('id')->all();
        $componente = AnalisisPasteurizadora::COMPONENTE_EXCENTRICOS;
        $componentesAplicablesCaptura = $lineaSeleccionada
            ? array_intersect_key(
                AnalisisPasteurizadora::COMPONENTES_LUBRICADOR,
                AnalisisPasteurizadora::getComponentesPorLinea($lineaSeleccionada->nombre),
            )
            : [];

        if ($this->isExcentricosCaptureProfile($request)) {
            $componente = $request->input('componente', $componente);
            $this->ensureLubricadorComponentForRestrictedProfile($request, $componente);
            $componente = strtoupper(trim($componente));

            if (!array_key_exists($componente, $componentesAplicablesCaptura)) {
                $componente = AnalisisPasteurizadora::COMPONENTE_EXCENTRICOS;
            }
        }

        $registros = empty($lineaIds)
            ? collect()
            : $this->analisisQuery()
                ->with(['linea', 'usuario'])
                ->whereIn('linea_id', $lineaIds)
                ->where('componente', $componente)
                ->orderByDesc('fecha_analisis')
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->get();

        $registrosAgrupados = $registros->groupBy(
            fn (AnalisisPasteurizadora $registro): string => $registro->linea_id . '|' . $registro->modulo
        );

        $filas = $lineasVisibles
            ->flatMap(function (Linea $linea) use ($componente, $registrosAgrupados) {
                $totalModulos = AnalisisPasteurizadora::getModulosPorLinea($linea->nombre);
                $resolved = AnalisisPasteurizadora::resolveComponentePorLinea($linea->nombre, $componente);

                if ($totalModulos < 1 || !$resolved) {
                    return [];
                }

                return collect(range(1, $totalModulos))->map(function (int $modulo) use ($linea, $componente, $resolved, $registrosAgrupados): array {
                    $clave = $linea->id . '|' . $modulo;
                    $registrosModulo = $registrosAgrupados->get($clave, collect());
                    $ultimoRegistro = $registrosModulo->first();
                    $indicadoresActivos = AnalisisPasteurizadora::getIndicadoresActivos(
                        $registrosModulo,
                        $linea->nombre,
                        $componente
                    );

                    return [
                        'linea' => $linea,
                        'modulo' => $modulo,
                        'componente_codigo' => $componente,
                        'componente_nombre' => $resolved['config']['nombre'] ?? 'Excentricos',
                        'total_componentes' => (int) ($resolved['config']['cantidad'] ?? 0),
                        'historial_count' => $registrosModulo->count(),
                        'ultimo_registro' => $ultimoRegistro,
                        'indicadores_activos' => $indicadoresActivos,
                        'capturar_url' => route($this->routeName('create-quick'), [
                            'linea_id' => $linea->id,
                            'modulo' => $modulo,
                            'componente' => $componente,
                        ]),
                    ];
                });
            })
            ->values();

        $pasteurizadoras = $filas
            ->groupBy(fn (array $fila): string => (string) $fila['linea']->id)
            ->map(function ($modulos): array {
                $linea = $modulos->first()['linea'];

                return [
                    'linea' => $linea,
                    'modulos' => $modulos->values(),
                    'total_modulos' => $modulos->count(),
                ];
            })
            ->values();
        $diagramaPasteurizadora = $this->resolvePasteurizadoraDiagram($lineaSeleccionada);

        return $this->renderView('excentricos-index', [
            'lineas' => $lineas,
            'lineaSeleccionada' => $lineaSeleccionada,
            'filas' => $filas,
            'pasteurizadoras' => $pasteurizadoras,
            'diagramaPasteurizadora' => $diagramaPasteurizadora,
            'componenteSeleccionado' => $componente,
            'componentesCaptura' => AnalisisPasteurizadora::COMPONENTES_LUBRICADOR,
            'componentesAplicablesCaptura' => $componentesAplicablesCaptura,
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function modalPayloadForAnalysisId(mixed $id): ?array
    {
        if (blank($id)) {
            return null;
        }

        $registro = $this->analisisQuery()
            ->with(['linea', 'usuario'])
            ->find($id);

        if (!$registro) {
            return null;
        }

        $imagenes = $registro->evidencia_fotos ?? [];

        if (is_string($imagenes)) {
            $imagenes = json_decode($imagenes, true) ?? [];
        }

        if (!is_array($imagenes)) {
            $imagenes = [];
        }

        $componentesRevisados = $registro->componentes_revisados_lista;

        if (is_string($componentesRevisados)) {
            $componentesRevisados = json_decode($componentesRevisados, true) ?? [];
        }

        if (!is_array($componentesRevisados)) {
            $componentesRevisados = [];
        }

        $actualizacionesQuery = $this->analisisQuery()
            ->with('usuario')
            ->where('linea_id', $registro->linea_id)
            ->where('modulo', $registro->modulo)
            ->where('componente', $registro->componente);

        if ($registro->es_registro_normal) {
            $actualizacionesQuery->normal();
        } else {
            $actualizacionesQuery->quick();
        }

        $actualizaciones = $actualizacionesQuery
            ->orderByDesc('created_at')
            ->get()
            ->map(function (AnalisisPasteurizadora $item) use ($registro): array {
                $componentes = $item->componentes_revisados_lista;

                if (is_string($componentes)) {
                    $componentes = json_decode($componentes, true) ?? [];
                }

                if (!is_array($componentes)) {
                    $componentes = [];
                }

                $fechas = $this->modalDateLabels($item);
                $requiereLado = AnalisisPasteurizadora::requiereLado($registro->linea?->nombre, $item->componente);

                return [
                    'id' => $item->id,
                    'tipo_registro' => $item->tipo_registro,
                    'tipo_registro_label' => $item->tipo_registro_label,
                    'fecha' => $fechas['fecha_analisis'],
                    'fecha_inicio' => $fechas['fecha_inicio'],
                    'fecha_fin' => $fechas['fecha_fin'],
                    'hora' => $item->created_at?->format('H:i'),
                    'orden' => $item->numero_orden,
                    'estado' => $item->estado,
                    'usuario_nombre' => $item->usuario?->name ?? $item->responsable ?? 'Usuario no registrado',
                    'actividad' => $item->actividad,
                    'lado' => $requiereLado ? $item->lado : null,
                    'mostrar_lado' => $requiereLado,
                    'nivel' => $item->nivel,
                    'componentes_revisados' => collect($componentes)
                        ->filter(fn ($numeroComponente) => is_numeric($numeroComponente))
                        ->map(fn ($numeroComponente) => (int) $numeroComponente)
                        ->values(),
                ];
            })
            ->values();

        $canDeleteAnalysis = auth()->user()?->canDeletePasteurizadoraAnalysis() ?? false;
        $fechas = $this->modalDateLabels($registro);
        $requiereLado = AnalisisPasteurizadora::requiereLado($registro->linea?->nombre, $registro->componente);

        return [
            'id' => $registro->id,
            'tipo_registro' => $registro->tipo_registro,
            'tipo_registro_label' => $registro->tipo_registro_label,
            'linea' => $registro->linea->nombre ?? 'Linea no registrada',
            'modulo' => $registro->modulo,
            'componente' => $registro->componente_nombre ?? $registro->componente,
            'lado' => $requiereLado ? $registro->lado : null,
            'mostrar_lado' => $requiereLado,
            'nivel' => $registro->nivel,
            'fecha_analisis' => $fechas['fecha_analisis'],
            'fecha_inicio' => $fechas['fecha_inicio'],
            'fecha_fin' => $fechas['fecha_fin'],
            'numero_orden' => $registro->numero_orden,
            'estado' => $registro->estado,
            'usuario_nombre' => $registro->usuario?->name ?? $registro->responsable ?? 'Usuario no registrado',
            'actividad' => $registro->actividad,
            'imagenes' => $imagenes,
            'componentes_revisados' => collect($componentesRevisados)
                ->filter(fn ($numeroComponente) => is_numeric($numeroComponente))
                ->map(fn ($numeroComponente) => (int) $numeroComponente)
                ->values(),
            'total_componentes' => $registro->total_componentes,
            'estado_por_nivel' => null,
            'pendientes_por_nivel' => [],
            'actualizaciones' => $actualizaciones,
            'edit_url' => route($this->routeName('edit'), $registro->id, false),
            'delete_url' => $canDeleteAnalysis ? route($this->routeName('destroy'), $registro->id, false) : null,
            'historial_url' => route($this->routeName('historial'), [
                'linea_id' => $registro->linea_id,
                'modulo' => $registro->modulo,
                'componente' => $registro->componente,
            ], false),
        ];
    }

    private function modalDateLabels(AnalisisPasteurizadora $registro): array
    {
        $fechaAnalisis = $registro->fecha_analisis ?? $registro->created_at;
        $fechaInicio = $registro->fecha_inicio ?? $fechaAnalisis;
        $fechaFin = $registro->fecha_fin ?? $fechaAnalisis;

        return [
            'fecha_analisis' => $fechaAnalisis?->format('d/m/Y'),
            'fecha_inicio' => $fechaInicio?->format('d/m/Y'),
            'fecha_fin' => $fechaFin?->format('d/m/Y'),
        ];
    }

        public function dashboard()
{
    $analisis = $this->analisisQuery()->with('linea')->latest()->take(10)->get();

    $total = $this->analisisQuery()->count();
    $danados = $this->analisisQuery()->whereIn('estado', AnalisisPasteurizadora::estadosDanado())->count();
    $cambiados = $this->analisisQuery()->where('estado', AnalisisPasteurizadora::ESTADO_CAMBIADO)->count();
    $requiereRevision = $this->analisisQuery()->where('estado', AnalisisPasteurizadora::ESTADO_REQUIERE_REVISION)->count();

    return view('pasteurizadora.dashboard', $this->sharedViewData(compact(
        'analisis',
        'total',
        'danados',
        'cambiados',
        'requiereRevision'
    )));
}
    // ============================================================
    // CREATE
    // ============================================================

    public function create(Request $request)
    {
        $lineaId = $request->get('linea_id');

        if (!$lineaId) {
            return redirect()->route($this->routeName('select-linea'))
                ->with('error', 'Debe seleccionar una línea primero');
        }

        $linea = Linea::findOrFail($lineaId);
        return $this->renderView('create', $this->buildCreateViewData($linea, $request));
    }

    public function createQuick(Request $request)
    {
        $lineaId = $request->get('linea_id');

        if (!$lineaId) {
            return redirect()->route($this->routeName('select-linea'))
                ->with('error', 'Debe seleccionar una linea primero');
        }

        $linea = Linea::findOrFail($lineaId);
        $modulo = $request->get('modulo');
        $componente = $request->get('componente');

        if ($this->isExcentricosCaptureProfile($request)) {
            if (!$this->isLubricadorComponent($componente)) {
                return redirect()
                    ->route($this->routeName('excentricos.index'))
                    ->with('error', 'Este acceso solo permite capturar excentricos, anillas, rodajas y pistas.');
            }

            $componente = strtoupper(trim($componente));
        }

        $totalModulos = AnalisisPasteurizadora::getModulosPorLinea($linea->nombre);
        $resolved = AnalisisPasteurizadora::resolveComponentePorLinea($linea->nombre, $componente);

        if (
            !$modulo
            || filter_var($modulo, FILTER_VALIDATE_INT) === false
            || (int) $modulo < 1
            || (int) $modulo > $totalModulos
            || !$componente
            || !$resolved
        ) {
            $fallbackRoute = $this->isExcentricosCaptureProfile($request)
                ? $this->routeName('excentricos.index')
                : $this->routeName('index');

            return redirect()
                ->route($fallbackRoute, $this->isExcentricosCaptureProfile($request)
                    ? $this->lubricadorIndexParameters($linea->id, $componente)
                    : ['linea_id' => $linea->id])
                ->with('error', 'Selecciona un recuadro de modulo y componente para capturar el analisis.');
        }

        $componenteKey = $resolved['key'];
        $requiereLado = AnalisisPasteurizadora::requiereLado($linea->nombre, $componenteKey);

        return $this->renderView('create-quick', [
            'linea' => $linea,
            'fechaSugerida' => $request->get('fecha', date('Y-m-d')),
            'modoQuick' => false,
            'modulo' => (int) $modulo,
            'componente' => $componenteKey,
            'nivel' => $request->get('nivel'),
            'lado' => $requiereLado ? $request->get('lado') : null,
            'requiereLado' => $requiereLado,
        ]);
    }

    // ============================================================
    // STORE
    // ============================================================

 public function store(Request $request)
    {
        $esQuick = $request->boolean('es_quick');

        if ($esQuick) {
            $this->normalizarRangoFechasQuick($request);
        }

        $validated = $request->validate([
            'linea_id' => 'required|exists:lineas,id',
            'modulo' => ['required', 'integer', $this->positiveIntegerRule('El modulo debe ser un numero entero mayor a 0.')],
            'nivel' => 'required|in:SUPERIOR,INFERIOR',
            'componente' => 'required|string',
            'lado' => 'nullable|in:VAPOR,PASILLO',
            'fecha_inicio' => [$esQuick ? 'required' : 'nullable', 'date'],
            'fecha_fin' => [$esQuick ? 'required' : 'nullable', 'date', 'after_or_equal:fecha_inicio'],
            'fecha_analisis' => [$esQuick ? 'nullable' : 'required', 'date'],
            'numero_orden' => ['nullable', 'regex:/^\d+$/', $this->maxStringLengthRule(50, 'El numero de orden no puede tener mas de 50 digitos.')],
            'estado' => 'required|in:' . implode(',', AnalisisPasteurizadora::ESTADOS),
            'actividad' => 'required|string',
            'evidencia_fotos' => 'nullable|array',
            'evidencia_fotos.*' => ['nullable', 'image', $this->maxUploadedFileKilobytesRule(ImageEvidenceOptimizer::UPLOAD_MAX_KILOBYTES, 'Cada imagen no puede superar los 12 MB.')],
            'componentes_revisados' => 'nullable',
            'numero_componente' => ['nullable', 'integer', $this->positiveIntegerRule('Seleccione un numero de componente valido.')],
        ], [
            'numero_orden.regex' => 'El numero de orden solo puede contener numeros.',
            'fecha_fin.after_or_equal' => 'La fecha final no puede ser anterior a la fecha de inicio.',
        ]);

        // Obtener la linea y validar la seleccion de componentes
        $linea = Linea::findOrFail($validated['linea_id']);
        $seleccionComponentes = $esQuick
            ? $this->resolverSeleccionComponentesRevisados($request, $linea, $validated)
            : $this->resolverSeleccionAnalisisNormal($request, $linea, $validated);
        $validated['componente'] = $seleccionComponentes['componente'];
        $validated['lado'] = $this->resolverLadoValidado($linea, $validated['componente'], $validated['lado'] ?? null);

        // Procesar imágenes
        $fotosPaths = [];
        if ($request->hasFile('evidencia_fotos')) {
            foreach ($request->file('evidencia_fotos') as $foto) {
                if ($foto) {
                    $fotosPaths[] = $this->guardarEvidenciaPasteurizadora($foto);
                }
            }
        }

        $analisis = AnalisisPasteurizadora::create([
            'area' => $this->currentArea(),
            'tipo_registro' => $esQuick
                ? AnalisisPasteurizadora::TIPO_REGISTRO_QUICK
                : AnalisisPasteurizadora::TIPO_REGISTRO_NORMAL,
            'linea_id' => $validated['linea_id'],
            'modulo' => $validated['modulo'],
            'nivel' => $validated['nivel'],
            'componente' => $validated['componente'],
            'lado' => $validated['lado'],
            'fecha_inicio' => $esQuick ? ($validated['fecha_inicio'] ?? null) : null,
            'fecha_fin' => $esQuick ? ($validated['fecha_fin'] ?? null) : null,
            'fecha_analisis' => $validated['fecha_analisis'],
            'numero_orden' => $esQuick ? null : ($validated['numero_orden'] ?? null),
            'estado' => $validated['estado'],
            'actividad' => $validated['actividad'],
            'evidencia_fotos' => $fotosPaths,
            'componentes_revisados' => $seleccionComponentes['componentes_revisados'],
            'cantidad_componentes_revisados' => count($seleccionComponentes['componentes_revisados']),
            'total_componentes' => $seleccionComponentes['total_componentes'],
            'brazos_torsion' => $seleccionComponentes['brazos_torsion'],
            'total_brazos_torsion' => $seleccionComponentes['total_brazos_torsion'],
            'usuario_id' => $request->user()?->id,
            'resuelto_por_cambio' => false,
        ]);

        // Marcar como resuelto si es necesario
        if ($validated['estado'] === AnalisisPasteurizadora::ESTADO_CAMBIADO) {
            $this->marcarRegistrosAnterioresComoResueltos($analisis);
        }

        $this->sincronizarHistoricoRevisados($analisis);
        $mensajeIa = $this->procesarMantenimientoAutomaticoSafely($analisis->fresh(['linea', 'usuario']));

        $siguienteRevision = AnalisisPasteurizadora::getSiguienteRevisionContexto(
            $validated['linea_id'],
            $validated['modulo'],
            $validated['componente'],
            $validated['nivel'],
            $validated['lado'],
            $this->currentArea(),
            $esQuick ? AnalisisPasteurizadora::TIPO_REGISTRO_QUICK : null
        );

        $mensaje = $siguienteRevision
            ? 'Análisis registrado correctamente. Puedes continuar con la siguiente revisión pendiente desde el tablero principal.'
            : 'Análisis registrado correctamente. Este proceso quedó terminado.';

        // Redirigir al índice con mensaje de éxito
        if (!$esQuick) {
            $mensaje = 'Analisis registrado correctamente.';
        }

        $redirect = redirect()
            ->route($this->routeName('index'), ['linea_id' => $validated['linea_id']])
            ->with('success', $mensaje);

        if ($mensajeIa) {
            $redirect->with('warning', $mensajeIa);
        }

        return $redirect;
    }

    public function storeQuick(Request $request)
    {
        $this->ensureLubricadorComponentForRestrictedProfile($request, $request->input('componente'));

        if ($this->isExcentricosCaptureProfile($request)) {
            $request->merge(['numero_orden' => null]);
        }

        $validated = $request->validate([
            'linea_id' => 'required|exists:lineas,id',
            'modulo' => ['required', 'integer', $this->positiveIntegerRule('El modulo debe ser un numero entero mayor a 0.')],
            'nivel' => 'required|in:SUPERIOR,INFERIOR',
            'componente' => 'required|string',
            'lado' => 'nullable|in:VAPOR,PASILLO',
            'fecha_analisis' => 'required|date',
            'numero_orden' => ['nullable', 'regex:/^\d{8}$/'],
            'estado' => 'required|in:' . implode(',', AnalisisPasteurizadora::ESTADOS),
            'actividad' => 'required|string',
            'evidencia_fotos' => 'nullable|array',
            'evidencia_fotos.*' => ['nullable', 'image', $this->maxUploadedFileKilobytesRule(ImageEvidenceOptimizer::UPLOAD_MAX_KILOBYTES, 'Cada imagen no puede superar los 12 MB.')],
            'componentes_revisados' => 'nullable',
        ], [
            'numero_orden.regex' => 'El numero de orden debe contener exactamente 8 digitos numericos.',
        ]);

        $linea = Linea::findOrFail($validated['linea_id']);
        $seleccionComponentes = $this->resolverSeleccionComponentesRevisionLibre($request, $linea, $validated);
        $validated['componente'] = $seleccionComponentes['componente'];
        $validated['lado'] = $this->resolverLadoValidado($linea, $validated['componente'], $validated['lado'] ?? null);

        if ($this->isExcentricosCaptureProfile($request)) {
            $validated['numero_orden'] = null;
        }

        $fotosPaths = [];
        if ($request->hasFile('evidencia_fotos')) {
            foreach ($request->file('evidencia_fotos') as $foto) {
                if ($foto) {
                    $fotosPaths[] = $this->guardarEvidenciaPasteurizadora($foto);
                }
            }
        }

        $analisis = AnalisisPasteurizadora::create([
            'area' => $this->currentArea(),
            'tipo_registro' => AnalisisPasteurizadora::TIPO_REGISTRO_NORMAL,
            'linea_id' => $validated['linea_id'],
            'modulo' => $validated['modulo'],
            'nivel' => $validated['nivel'],
            'componente' => $validated['componente'],
            'lado' => $validated['lado'],
            'fecha_inicio' => null,
            'fecha_fin' => null,
            'fecha_analisis' => $validated['fecha_analisis'],
            'numero_orden' => $validated['numero_orden'] ?? null,
            'estado' => $validated['estado'],
            'actividad' => $validated['actividad'],
            'evidencia_fotos' => $fotosPaths,
            'componentes_revisados' => $seleccionComponentes['componentes_revisados'],
            'cantidad_componentes_revisados' => count($seleccionComponentes['componentes_revisados']),
            'total_componentes' => $seleccionComponentes['total_componentes'],
            'brazos_torsion' => $seleccionComponentes['brazos_torsion'],
            'total_brazos_torsion' => $seleccionComponentes['total_brazos_torsion'],
            'usuario_id' => $request->user()?->id,
            'resuelto_por_cambio' => false,
        ]);

        if ($validated['estado'] === AnalisisPasteurizadora::ESTADO_CAMBIADO) {
            $this->marcarRegistrosAnterioresComoResueltos($analisis);
        }

        $this->sincronizarHistoricoRevisados($analisis);
        $mensajeIa = $this->isExcentricosCaptureProfile($request)
            ? null
            : $this->procesarMantenimientoAutomaticoSafely($analisis->fresh(['linea', 'usuario']));

        $redirect = $this->isExcentricosCaptureProfile($request)
            ? redirect()
                ->route($this->routeName('excentricos.index'), $this->lubricadorIndexParameters($validated['linea_id'], $validated['componente']))
                ->with('success', 'Revision de ' . AnalisisPasteurizadora::COMPONENTES_LUBRICADOR[$validated['componente']] . ' registrada correctamente.')
            : redirect()
                ->route($this->routeName('index'), ['linea_id' => $validated['linea_id']])
                ->with('success', 'Analisis registrado correctamente.');

        if ($mensajeIa) {
            $redirect->with('warning', $mensajeIa);
        }

        return $redirect;
    }

    private function normalizarRangoFechasQuick(Request $request): void
    {
        $fechaAnalisis = $request->input('fecha_analisis');
        $fechaInicio = $request->input('fecha_inicio') ?: null;
        $fechaFin = $request->input('fecha_fin') ?: null;

        if ($fechaAnalisis) {
            $fechaInicio = $fechaInicio ?: $fechaAnalisis;
            $fechaFin = $fechaFin ?: $fechaAnalisis;
        }

        $request->merge([
            'fecha_inicio' => $fechaInicio,
            'fecha_fin' => $fechaFin,
            'fecha_analisis' => $fechaFin ?: $fechaAnalisis,
        ]);
    }

    private function resolverLadoValidado(Linea $linea, string $componente, ?string $lado): ?string
    {
        if (!AnalisisPasteurizadora::requiereLado($linea->nombre, $componente)) {
            return null;
        }

        if (!$lado) {
            throw ValidationException::withMessages([
                'lado' => 'Seleccione el lado de la revision.',
            ]);
        }

        return $lado;
    }

    private function guardarEvidenciaPasteurizadora($foto): string
    {
        return app(ImageEvidenceOptimizer::class)->store($foto, $this->evidenciasDir, [
            'base_name' => now()->format('Ymd_His') . '_' . uniqid(),
            'mirror_to_storage' => true,
        ]);
    }

    private function eliminarEvidenciaPasteurizadora(?string $foto): void
    {
        if (!$foto) {
            return;
        }

        $ruta = public_path('storage/' . ltrim(str_replace('\\', '/', $foto), '/'));

        if (is_file($ruta)) {
            unlink($ruta);
        }
    }



    private function marcarRegistrosAnterioresComoResueltos($nuevoAnalisis)
    {
        $componentesObjetivo = AnalisisPasteurizadora::normalizarComponentesRevisados(
            $nuevoAnalisis->componentes_revisados ?? []
        );

        $registrosAnteriores = $this->analisisQuery()
            ->where('linea_id', $nuevoAnalisis->linea_id)
            ->where('modulo', $nuevoAnalisis->modulo)
            ->where('componente', $nuevoAnalisis->componente)
            ->whereIn('estado', AnalisisPasteurizadora::estadosDanado())
            ->where('resuelto_por_cambio', false)
            ->when($nuevoAnalisis->id ?? null, fn ($query) => $query->where('id', '!=', $nuevoAnalisis->id))
            ->get();

        if (!empty($componentesObjetivo)) {
            $registrosAnteriores = $registrosAnteriores->filter(function ($registro) use ($componentesObjetivo) {
                $componentesRegistro = AnalisisPasteurizadora::normalizarComponentesRevisados(
                    $registro->componentes_revisados
                );

                return !empty(array_intersect($componentesObjetivo, $componentesRegistro));
            });
        }

        foreach ($registrosAnteriores as $registro) {
            $numeroOrden = $nuevoAnalisis->numero_orden ?: 'sin numero de orden';

            $registro->update([
                'resuelto_por_cambio' => true,
                'fecha_resolucion' => now(),
                'nota_resolucion' => "Resuelto por cambio en orden #{$numeroOrden}"
            ]);
        }
    }

    private function procesarMantenimientoAutomaticoSafely(AnalisisPasteurizadora $analisis): ?string
    {
        try {
            app(PasteurizadoraMaintenanceOrchestrator::class)->processAnalysis($analisis);

            return null;
        } catch (Throwable $exception) {
            Log::warning('El analisis de pasteurizadora se guardo, pero fallo la automatizacion de mantenimiento.', [
                'analisis_id' => $analisis->id,
                'linea_id' => $analisis->linea_id,
                'area' => $analisis->area,
                'componente' => $analisis->componente,
                'error' => $exception->getMessage(),
            ]);

            return 'La sugerencia IA no pudo generarse en este momento; revisa la configuracion SSL/API.';
        }
    }

    // ============================================================
    // SHOW, EDIT, UPDATE, DELETE
    // ============================================================

    public function show($id)
    {
        $analisis = $this->analisisQuery()->with(['linea', 'usuario'])->findOrFail($id);
        $tendenciaDanos = app(TendenciaDanosService::class);
        $fechaReferencia = $analisis->fecha_analisis?->copy() ?? now();
        $tendencia52124 = $analisis->linea
            ? $tendenciaDanos->calcularParaLinea(
                $analisis->linea,
                TendenciaDanosService::TIPO_PASTEURIZADORAS,
                $fechaReferencia,
                $tendenciaDanos->ventanas52124()
            )
            : $tendenciaDanos->resumenVacio($tendenciaDanos->ventanas52124());
        $tendencia30147 = $analisis->linea
            ? $tendenciaDanos->calcularParaLinea(
                $analisis->linea,
                TendenciaDanosService::TIPO_PASTEURIZADORAS,
                $fechaReferencia,
                $tendenciaDanos->ventanas30147()
            )
            : $tendenciaDanos->resumenVacio($tendenciaDanos->ventanas30147());

        return $this->renderView('show', compact('analisis', 'tendencia52124', 'tendencia30147'));
    }

    public function edit(Request $request, $id)
    {
        $analisis = $this->analisisQuery()->with('usuario')->findOrFail($id);
        $this->ensureLubricadorComponentForRestrictedProfile($request, $analisis->componente);
        $lineas = Linea::all();
        return $this->renderView('edit', compact('analisis', 'lineas'));
    }

    public function update(Request $request, $id)
    {
        $analisis = $this->analisisQuery()->findOrFail($id);
        $this->ensureLubricadorComponentForRestrictedProfile($request, $analisis->componente);
        $esQuick = $analisis->es_registro_quick;
        $componenteAnterior = $analisis->componente;

        $validated = $request->validate([
            'modulo' => ['nullable', 'integer', $this->positiveIntegerRule('El modulo debe ser un numero entero mayor a 0.')],
            'componente' => 'nullable|string',
            'nivel' => 'nullable|in:SUPERIOR,INFERIOR',
            'fecha_analisis' => 'nullable|date',
            'numero_orden' => ['nullable', 'regex:/^\d+$/', $this->maxStringLengthRule(50, 'El numero de orden no puede tener mas de 50 digitos.')],
            'actividad' => 'nullable|string',
            'estado' => 'nullable|string|in:' . implode(',', AnalisisPasteurizadora::ESTADOS),
            'lado' => 'nullable|in:VAPOR,PASILLO',
            'observaciones' => 'nullable|string',
            'componentes_revisados' => 'nullable|array',
            'numero_componente' => ['nullable', 'integer', $this->positiveIntegerRule('Seleccione un numero de componente valido.')],
            'evidencia_fotos' => 'nullable|array',
            'evidencia_fotos.*' => ['nullable', 'image', $this->maxUploadedFileKilobytesRule(5120, 'Cada imagen no puede superar los 5 MB.')],
            'eliminar_fotos' => 'nullable|array',
            'eliminar_fotos.*' => ['integer', $this->zeroOrPositiveIntegerRule('El indice de la foto a eliminar no es valido.')],
        ], [
            'numero_orden.regex' => 'El numero de orden solo puede contener numeros.',
        ]);

        unset($validated['eliminar_fotos'], $validated['responsable']);

        $contextoActualizado = [
            'modulo' => $validated['modulo'] ?? $analisis->modulo,
            'componente' => $validated['componente'] ?? $analisis->componente,
            'nivel' => $validated['nivel'] ?? $analisis->nivel,
            'lado' => $validated['lado'] ?? $analisis->lado,
        ];

        $seleccionComponentes = $esQuick
            ? $this->resolverSeleccionComponentesRevisados(
                $request,
                $analisis->linea,
                $contextoActualizado,
                $analisis
            )
            : $this->resolverSeleccionAnalisisNormal($request, $analisis->linea, $contextoActualizado);
        $validated['componente'] = $seleccionComponentes['componente'];
        $this->ensureLubricadorComponentForRestrictedProfile($request, $validated['componente']);
        $validated['lado'] = $this->resolverLadoValidado($analisis->linea, $validated['componente'], $contextoActualizado['lado'] ?? null);

        if (
            isset($validated['estado'])
            && $validated['estado'] === AnalisisPasteurizadora::ESTADO_CAMBIADO
            && $analisis->estado !== AnalisisPasteurizadora::ESTADO_CAMBIADO
        ) {
            $tempAnalisis = (object)[
                'linea_id' => $analisis->linea_id,
                'modulo' => $validated['modulo'] ?? $analisis->modulo,
                'componente' => $validated['componente'] ?? $analisis->componente,
                'numero_orden' => array_key_exists('numero_orden', $validated) ? $validated['numero_orden'] : $analisis->numero_orden,
                'componentes_revisados' => $seleccionComponentes['componentes_revisados'],
                'total_componentes' => $seleccionComponentes['total_componentes'],
            ];
            $this->marcarRegistrosAnterioresComoResueltos($tempAnalisis);
        }

        $componentesRevisados = $seleccionComponentes['componentes_revisados'];

        // Agregar componentes revisados a validated solo si hay valores
        if (!empty($componentesRevisados)) {
            $validated['componentes_revisados'] = $componentesRevisados;
            $validated['cantidad_componentes_revisados'] = count($componentesRevisados);
            $validated['total_componentes'] = $seleccionComponentes['total_componentes'];
            $validated['brazos_torsion'] = $seleccionComponentes['brazos_torsion'];
            $validated['total_brazos_torsion'] = $seleccionComponentes['total_brazos_torsion'];
        } elseif (isset($validated['componentes_revisados']) && empty($validated['componentes_revisados'])) {
            // Si enviaron array vacío, no incluir el campo
            unset($validated['componentes_revisados']);
        }

        $fotosExistentes = $analisis->evidencia_fotos ?? [];
        if (!is_array($fotosExistentes)) {
            $fotosExistentes = json_decode($fotosExistentes, true) ?? [];
        }

        if ($request->filled('eliminar_fotos')) {
            foreach ($request->input('eliminar_fotos', []) as $index) {
                if (isset($fotosExistentes[$index])) {
                    $this->eliminarEvidenciaPasteurizadora($fotosExistentes[$index]);
                    unset($fotosExistentes[$index]);
                }
            }

            $fotosExistentes = array_values($fotosExistentes);
        }

        if ($request->hasFile('evidencia_fotos')) {
            foreach ($request->file('evidencia_fotos', []) as $foto) {
                if ($foto && $foto->isValid()) {
                    $fotosExistentes[] = $this->guardarEvidenciaPasteurizadora($foto);
                }
            }
        }

        $validated['evidencia_fotos'] = $fotosExistentes;

        $analisis->update($validated);
        $this->sincronizarHistoricoRevisados($analisis);

        if ($componenteAnterior && $componenteAnterior !== $analisis->componente) {
            $this->sincronizarHistoricoRevisados($analisis, $componenteAnterior);
        }

        $mensajeIa = $this->procesarMantenimientoAutomaticoSafely($analisis->fresh(['linea', 'usuario']));

        if ($this->isExcentricosCaptureProfile($request)) {
            $redirect = redirect()
                ->route($this->routeName('excentricos.index'), $this->lubricadorIndexParameters($analisis->linea_id, $analisis->componente))
                ->with('success', 'Revision actualizada correctamente.');

            if ($mensajeIa) {
                $redirect->with('warning', $mensajeIa);
            }

            return $redirect;
        }

        $redirect = redirect()
            ->route($this->routeName('index'), ['linea_id' => $analisis->linea_id])
            ->with('success', 'Análisis actualizado correctamente.');
        if ($mensajeIa) {
            $redirect->with('warning', $mensajeIa);
        }

        return $redirect;
    }

    public function destroy(Request $request, $id)
    {
        abort_unless($request->user()?->canDeletePasteurizadoraAnalysis(), 403, 'No tienes permiso para eliminar analisis.');

        $analisis = $this->analisisQuery()->findOrFail($id);
        $analisis->loadMissing('linea');

        app(AnalysisDeletionLogger::class)->log($request->user(), $analisis, 'pasteurizadora', 'Pasteurizadora - ' . $this->areaLabel, [
            'area' => $this->currentArea(),
            'modulo' => $analisis->modulo,
            'nivel' => $analisis->nivel,
            'lado' => $analisis->lado,
            'componente' => $analisis->componente_nombre,
            'estado' => $analisis->estado,
            'numero_orden' => $analisis->numero_orden,
            'fecha_analisis' => $analisis->fecha_analisis?->toDateString(),
        ]);

        if ($analisis->evidencia_fotos) {
            foreach ($analisis->evidencia_fotos as $foto) {
                $this->eliminarEvidenciaPasteurizadora($foto);
            }
        }

        $componenteEliminado = $analisis->componente;
        $analisis->delete();
        $this->sincronizarHistoricoRevisados($analisis, $componenteEliminado);

        return redirect()->route($this->routeName('index'))
            ->with('success', 'Registro eliminado correctamente');
    }

    // ============================================================
    // VISTAS AUXILIARES
    // ============================================================

   public function selectLinea()
{
    $nombres = $this->pasteurizadoraNombresConfigurados();

    foreach ($nombres as $nombre) {
        \App\Models\Linea::firstOrCreate(['nombre' => $nombre]);
    }

    $lineas = \App\Models\Linea::whereIn('nombre', $nombres)->get()->keyBy('nombre');

    return $this->renderView('select-linea', compact('lineas'));
}

    public function historial(Request $request)
    {
        $query = $this->analisisQuery()
            ->with('linea')
            ->orderBy('fecha_analisis', 'desc');

        if ($this->isExcentricosCaptureProfile($request)) {
            $query->whereIn('componente', array_keys(AnalisisPasteurizadora::COMPONENTES_LUBRICADOR));
        }

        if ($request->filled('linea_id')) {
            $query->where('linea_id', $request->linea_id);
        }
        if ($request->filled('modulo')) {
            $query->where('modulo', $request->modulo);
        }
        if ($request->filled('componente')) {
            $query->where('componente', $request->componente);
        }
        if ($request->filled('estado')) {
            $query->where('estado', $request->estado);
        }
        if ($request->filled('resueltos')) {
            $query->where('resuelto_por_cambio', $request->resueltos === 'si');
        }
        if ($request->filled('fecha_inicio')) {
            $query->whereDate('fecha_analisis', '>=', $request->fecha_inicio);
        }
        if ($request->filled('fecha_fin')) {
            $query->whereDate('fecha_analisis', '<=', $request->fecha_fin);
        }

        $analisis = (clone $query)->select(\App\Support\PasteurizadoraHistoryPages::METADATA_COLUMNS)->get();

        // Filtrar análisis incompletos o pendientes si no son del día actual
        $hoy = now()->toDateString();
        $analisis = $analisis->filter(function($item) use ($hoy) {
            $fechaAnalisis = $item->fecha_analisis?->toDateString();

            if ($item->es_registro_normal) {
                return true;
            }

            // Si es del hoy, mostrar siempre
            if ($fechaAnalisis === $hoy) {
                return true;
            }

            // Si no es de hoy, solo mostrar si está "Cambiado" o "Buen estado"
            return in_array($item->estado, [
                AnalisisPasteurizadora::ESTADO_CAMBIADO,
                AnalisisPasteurizadora::ESTADO_BUENO,
                AnalisisPasteurizadora::ESTADO_REQUIERE_REVISION,
            ], true);
        });

        $lineas = $this->getLineasPasteurizadora();

        $history = app(\App\Support\PasteurizadoraHistoryPages::class)->build(
            $analisis,
            $request,
            fn ($ids) => $ids->chunk(500)->flatMap(fn ($chunk) => (clone $query)
                ->whereKey($chunk->all())->with('usuario')->get())
        );

        return $this->renderView('historial', $history + compact('lineas'));
    }

    // ============================================================
    // PLAN DE ACCIÃ“N
    // ============================================================

    public function planAccion(Request $request)
    {
        return redirect()->route('plan-accion.index', array_filter([
            'tipo' => 'pasteurizadora',
            'linea_id' => $request->get('linea_id'),
        ]));
    }

    public function createPlanAccion(Request $request)
    {
        return redirect()->route('plan-accion.create', array_filter([
            'tipo' => 'pasteurizadora',
            'linea_id' => $request->get('linea_id'),
        ]));
    }

    // ============================================================
    // HISTÃ“RICO DE REVISADOS
    // ============================================================

    public function historicoRevisados(Request $request)
    {
        // Obtener todas las lÃ­neas de pasteurizadora (P-03 a P-14)
        $lineasPasteurizadora = $this->getLineasPasteurizadora();
        $lineas = $lineasPasteurizadora;

        $lineaSeleccionada = null;
        $mostrarTodas = false;
        $lineaId = $request->get('linea_id');

        if ($lineaId === 'all') {
            $mostrarTodas = true;
        } elseif ($lineaId) {
            $lineaSeleccionada = Linea::find($lineaId);
        } elseif ($lineasPasteurizadora->isNotEmpty()) {
            $lineaSeleccionada = $lineasPasteurizadora->first();
        }

        // Obtener todos los componentes para mostrar
        $componentesModulos = collect();

        $modulosHistorico = collect();
        $estadisticas = [];
        $totalGeneral = 0;
        $totalRevisado = 0;

        $lineasHistorico = $mostrarTodas
            ? $lineasPasteurizadora
            : collect($lineaSeleccionada ? [$lineaSeleccionada] : []);

        $revisionesAgrupadas = $this->getRevisionesDetalladasHistorico($lineasHistorico);

        foreach ($lineasHistorico as $linea) {
            $historicoLinea = $this->buildHistoricoLinea(
                $linea,
                $revisionesAgrupadas,
                $componentesModulos,
                $estadisticas
            );

            $modulosHistorico->push($historicoLinea);
            $totalGeneral += $historicoLinea['totales']['total'];
            $totalRevisado += $historicoLinea['totales']['revisado'];
        }

        // Calcular estadísticas
        if ($lineasHistorico->isNotEmpty()) {
            $estadisticas['resumen'] = [
                'total_general' => $totalGeneral,
                'total_revisado' => $totalRevisado,
                'porcentaje_general' => $totalGeneral > 0 ? round(($totalRevisado / $totalGeneral) * 100) : 0,
            ];
        }

        return $this->renderExternalView($this->historicoViewPath, compact(
            'lineas',
            'lineasPasteurizadora',
            'lineaSeleccionada',
            'componentesModulos',
            'modulosHistorico',
            'estadisticas',
            'mostrarTodas'
        ));
    }

    public function exportExcel(Request $request)
    {
        $query = $this->getConsultaAnalisisPasteurizadoraParaExportar($request);
        $filename = 'analisis_pasteurizadora_' . now()->format('Ymd_His') . '.xlsx';

        if (!$this->supportsChunkedExportSnapshot($query->getConnection())) {
            return Excel::download(new \App\Exports\AnalisisPasteurizadoraExport($query->get()), $filename);
        }

        return $query->getConnection()->transaction(fn () => Excel::download(
            new \App\Exports\AnalisisPasteurizadoraQueryExport($query), $filename
        ));
    }

    private function supportsChunkedExportSnapshot(\Illuminate\Database\Connection $connection): bool
    {
        $driver = $connection->getDriverName();
        if ($driver === 'sqlite') return true;
        if (!in_array($driver, ['mysql', 'mariadb'], true)) return false;
        $variables = method_exists($connection, 'isMaria') && $connection->isMaria()
            ? ['tx_isolation', 'transaction_isolation'] : ['transaction_isolation', 'tx_isolation'];
        foreach ($variables as $variable) {
            try {
                $isolation = $connection->selectOne("SELECT @@{$variable} AS isolation_level");
                return strtoupper((string) $isolation->isolation_level) === 'REPEATABLE-READ';
            } catch (\Illuminate\Database\QueryException $exception) {
                // Older MySQL exposes tx_isolation only. Do not hide other SQL errors.
                if ((int) ($exception->errorInfo[1] ?? 0) !== 1193) throw $exception;
            }
        }
        return false;
    }

    public function exportPdf(Request $request)
    {
        $analisis = $this->getAnalisisPasteurizadoraParaExportar($request);
        $linea = $request->filled('linea_id') && $request->linea_id !== 'todas'
            ? Linea::find($request->linea_id)
            : null;
        $fechaInicio = $request->filled('fecha_inicio') ? $request->fecha_inicio : null;
        $fechaFin = $request->filled('fecha_fin') ? $request->fecha_fin : null;
        $tituloDocumento = $linea
            ? 'Reporte de Pasteurizadora ' . $linea->nombre
            : 'Reporte General de Pasteurizadoras';
        $filename = $linea
            ? 'reporte_pasteurizadora_' . $linea->nombre . '_' . now()->format('Ymd_His') . '.pdf'
            : 'reporte_pasteurizadoras_' . now()->format('Ymd_His') . '.pdf';
        $tendenciaDanos = app(TendenciaDanosService::class);
        $tendenciasAnalisis = $analisis->mapWithKeys(function (AnalisisPasteurizadora $item) use ($tendenciaDanos) {
            return [
                $item->id => [
                    '52124' => $item->linea
                        ? $tendenciaDanos->calcularParaLinea(
                            $item->linea,
                            TendenciaDanosService::TIPO_PASTEURIZADORAS,
                            $item->fecha_analisis?->copy() ?? now(),
                            $tendenciaDanos->ventanas52124()
                        )
                        : $tendenciaDanos->resumenVacio($tendenciaDanos->ventanas52124()),
                    '30147' => $item->linea
                        ? $tendenciaDanos->calcularParaLinea(
                            $item->linea,
                            TendenciaDanosService::TIPO_PASTEURIZADORAS,
                            $item->fecha_analisis?->copy() ?? now(),
                            $tendenciaDanos->ventanas30147()
                        )
                        : $tendenciaDanos->resumenVacio($tendenciaDanos->ventanas30147()),
                ],
            ];
        });

        return Pdf::loadView('pasteurizadora.pdf.analisis', $this->sharedViewData(compact(
            'analisis',
            'linea',
            'fechaInicio',
            'fechaFin',
            'tituloDocumento',
            'tendenciasAnalisis'
        )))
            ->setPaper('a4', 'landscape')
            ->download($filename);
    }

    public function exportProcess(Request $request)
    {
        $formato = $request->get('formato', $request->get('export_format', 'excel'));

        return $formato === 'pdf'
            ? $this->exportPdf($request)
            : $this->exportExcel($request);
    }

    // ============================================================
    // MÃ‰TODOS AJAX
    // ============================================================

    public function getComponentesPorLineaAjax(Request $request)
    {
        $lineaId = $request->get('linea_id');
        $linea = Linea::find($lineaId);

        if (!$linea) {
            return response()->json([]);
        }

        $componentes = AnalisisPasteurizadora::getComponentesPorLinea($linea->nombre);

        return response()->json($componentes);
    }

    public function getRemainingComponentsAjax(Request $request)
    {
        $lineaId = $request->get('linea_id');
        $modulo = $request->get('modulo');
        $componente = $request->get('componente');
        $lado = $request->get('lado');
        $nivel = $request->get('nivel');

        if (!$lineaId || !$modulo || !$componente) {
            return response()->json([
                'success' => false,
                'message' => 'ParÃ¡metros incompletos'
            ], 400);
        }

        $linea = is_scalar($lineaId) ? Linea::find($lineaId) : null;
        $revisionContext = $linea ? new \App\Support\PasteurizadoraRevisionContext($linea) : null;
        $componentesDisponibles = AnalisisPasteurizadora::getComponentesDisponiblesSeguimiento($lineaId, $modulo, $componente, $lado, $nivel, null, $this->currentArea(), $revisionContext);
        $componentesPendientes = count($componentesDisponibles);

        // Obtener los componentes ya revisados que no se pueden reabrir en seguimiento
        $componentesYaRevisados = AnalisisPasteurizadora::getComponentesBloqueadosSeguimiento($lineaId, $modulo, $componente, $lado, $nivel, null, $this->currentArea(), $revisionContext);
        $cantidadComponentesRevisados = count($componentesYaRevisados);

        // Obtener lados pendientes
        $ladosPendientes = AnalisisPasteurizadora::getLadosPendientes($lineaId, $modulo, $componente, $nivel, $this->currentArea(), AnalisisPasteurizadora::TIPO_REGISTRO_QUICK, $revisionContext);

        return response()->json([
            'success' => true,
            'componentes_pendientes' => $componentesPendientes,
            'cantidad_componentes_revisados' => $cantidadComponentesRevisados,
            'componentes_ya_revisados' => $componentesYaRevisados,
            'lados_pendientes' => $ladosPendientes,
        ]);
    }

    public function getRevisionContextAjax(Request $request)
    {
        $request->validate([
            'linea_id' => 'required|exists:lineas,id',
            'modulo' => ['required', 'integer', $this->positiveIntegerRule('El modulo debe ser un numero entero mayor a 0.')],
            'componente' => 'required|string',
            'lado' => 'nullable|in:VAPOR,PASILLO',
            'nivel' => 'nullable|in:SUPERIOR,INFERIOR',
        ]);

        $linea = Linea::findOrFail($request->linea_id);
        $contexto = $this->resolveRevisionContext(
            $linea,
            $request->modulo,
            $request->componente,
            $request->lado,
            $request->nivel,
        );

        return response()->json([
            'success' => true,
            'modulo' => $request->modulo,
            'componente' => $contexto['componente'],
            'componente_key' => $contexto['componenteKey'],
            'nombre_componente' => $contexto['nombreComponente'],
            'total_componentes' => $contexto['totalComponentes'],
            'componentes_pendientes' => $contexto['componentesPendientes'],
            'cantidad_componentes_revisados' => $contexto['cantidadComponentesRevisados'],
            'componentes_ya_revisados' => $contexto['componentesYaRevisados'],
            'lados_pendientes' => $contexto['ladosPendientes'],
            'estado_revision' => $contexto['estadoRevision'],
            'nivel' => $contexto['nivel'],
            'lado' => $contexto['lado'],
            'siguiente_revision' => $contexto['siguienteRevision'],
        ]);
    }

    public function getPiezasDisponiblesAjax(Request $request)
    {
        $request->validate([
            'linea_id' => 'required|exists:lineas,id',
            'modulo' => ['required', 'integer', $this->positiveIntegerRule('El modulo debe ser un numero entero mayor a 0.')],
            'componente' => 'required|string',
            'lado' => 'nullable|in:VAPOR,PASILLO',
            'nivel' => 'nullable|in:SUPERIOR,INFERIOR',
        ]);

        $linea = Linea::findOrFail($request->linea_id);
        $resolved = AnalisisPasteurizadora::resolveComponentePorLinea($linea->nombre, $request->componente);

        if (!$resolved) {
            return response()->json([
                'success' => false,
                'message' => 'Componente no valido para la pasteurizadora seleccionada.',
            ], 422);
        }

        $componentesDisponibles = AnalisisPasteurizadora::getComponentesDisponiblesSeguimiento(
            $linea->id,
            $request->modulo,
            $resolved['key'],
            $request->lado,
            $request->nivel,
            null,
            $this->currentArea()
        );

        return response()->json([
            'success' => true,
            'piezas_disponibles' => $componentesDisponibles,
            'componentes_disponibles' => $componentesDisponibles,
            'total_disponibles' => count($componentesDisponibles),
        ]);
    }

    public function getActividadesPorModulo(Request $request)
    {
        $query = $this->analisisQuery()
            ->when($request->filled('linea_id'), fn ($query) => $query->where('linea_id', $request->linea_id))
            ->when($request->filled('modulo'), fn ($query) => $query->where('modulo', $request->modulo))
            ->when($request->filled('componente'), fn ($query) => $query->where('componente', $request->componente))
            ->whereNotNull('actividad')
            ->latest('fecha_analisis')
            ->latest('created_at');

        return response()->json([
            'success' => true,
            'actividades' => $query->limit(30)->pluck('actividad')->filter()->unique()->values(),
        ]);
    }

    public function getEstadisticasComponentesAjax(Request $request)
    {
        $query = $this->analisisQuery()
            ->when($request->filled('linea_id'), fn ($query) => $query->where('linea_id', $request->linea_id))
            ->when($request->filled('modulo'), fn ($query) => $query->where('modulo', $request->modulo))
            ->when($request->filled('componente'), fn ($query) => $query->where('componente', $request->componente))
            ->when($request->filled('nivel'), fn ($query) => $query->where('nivel', $request->nivel))
            ->when($request->filled('lado'), fn ($query) => $query->where('lado', $request->lado))
            ->where('resuelto_por_cambio', false);

        $registros = $query->get();

        return response()->json([
            'success' => true,
            'total' => $registros->count(),
            'buen_estado' => $registros->where('estado', AnalisisPasteurizadora::ESTADO_BUENO)->count(),
            'requiere_revision' => $registros->where('estado', AnalisisPasteurizadora::ESTADO_REQUIERE_REVISION)->count(),
            'desgaste' => $registros->whereIn('estado', AnalisisPasteurizadora::ESTADOS_DESGASTE)->count(),
            'danado' => $registros->whereIn('estado', AnalisisPasteurizadora::estadosDanado())->count(),
            'cambiado' => $registros->where('estado', AnalisisPasteurizadora::ESTADO_CAMBIADO)->count(),
        ]);
    }

    public function deleteFoto($id, $fotoIndex)
    {
        $analisis = $this->analisisQuery()->findOrFail($id);

        if (isset($analisis->evidencia_fotos[$fotoIndex])) {
            $this->eliminarEvidenciaPasteurizadora($analisis->evidencia_fotos[$fotoIndex]);
            $fotos = $analisis->evidencia_fotos;
            unset($fotos[$fotoIndex]);
            $analisis->evidencia_fotos = array_values($fotos);
            $analisis->save();

            return redirect()->back()->with('success', 'Foto eliminada correctamente');
        }

        return redirect()->back()->with('error', 'No se pudo eliminar la foto');
    }
    public function analisis52124(Request $request)
    {
        return redirect()->route('analisis-tendencia-mensual.pasteurizadora.index', $request->only('linea_id'));
    }
    public function getEstadisticasTendencia52124(Request $request)
    {
        $validated = $request->validate([
            'linea_id' => 'nullable|exists:lineas,id',
            'componente' => 'nullable|string',
            'periodo' => 'nullable|in:52,12,4',
        ]);

        $periodo = $validated['periodo'] ?? '52';
        $lineas = $this->getLineasPasteurizadora();
        $linea = !empty($validated['linea_id'])
            ? $lineas->firstWhere('id', (int) $validated['linea_id'])
            : $lineas->first();

        if (!$linea) {
            return response()->json([
                'labels' => [],
                'valores' => [],
                'promedio' => null,
                'tendencia' => null,
                'mejor_valor' => null,
                'mejor_fecha' => null,
            ]);
        }

        $tendenciaDanos = app(TendenciaDanosService::class);
        $rows = $tendenciaDanos
            ->construirFilasMensuales($linea, TendenciaDanosService::TIPO_PASTEURIZADORAS)
            ->sortBy(fn ($item) => sprintf('%04d%02d', $item->anio, $item->mes))
            ->values();
        $campo = match ($periodo) {
            '12' => 'total_danos_12_semanas',
            '4' => 'total_danos_4_semanas',
            default => 'total_danos_52_semanas',
        };

        $valores = $rows->pluck($campo)->map(fn ($valor) => round((float) $valor, 2))->values();
        $ultimo = $valores->last();
        $anterior = $valores->count() > 1 ? $valores[$valores->count() - 2] : null;
        $variacion = $ultimo !== null && $anterior !== null ? round($ultimo - $anterior, 2) : null;
        $mejorRegistro = $rows->sortByDesc($campo)->first();

        return response()->json([
            'labels' => $rows->map(fn ($item) => $item->periodo)->values(),
            'valores' => $valores,
            'promedio' => $valores->isNotEmpty() ? number_format($valores->avg(), 2) : null,
            'tendencia' => $this->formatearTendencia52124($variacion),
            'mejor_valor' => $mejorRegistro ? number_format((float) $mejorRegistro->{$campo}, 2) : null,
            'mejor_fecha' => $mejorRegistro?->periodo,
        ]);
    }

    public function showAnalisis52124Json($id)
    {
        $analisis = AnalisisPasteurizadora::with('linea')->findOrFail($id);
        $tendenciaDanos = app(TendenciaDanosService::class);
        $resumen = $analisis->linea
            ? $tendenciaDanos->calcularParaLinea(
                $analisis->linea,
                TendenciaDanosService::TIPO_PASTEURIZADORAS,
                $analisis->fecha_analisis?->copy() ?? now(),
                $tendenciaDanos->ventanas52124()
            )
            : $tendenciaDanos->resumenVacio($tendenciaDanos->ventanas52124());
        $ventanas = collect($resumen['ventanas'] ?? [])->keyBy('key');

        return response()->json([
            'id' => $analisis->id,
            'valor_actual_52' => $ventanas->get('semanas_52')['current'] ?? 0,
            'valor_actual_12' => $ventanas->get('semanas_12')['current'] ?? 0,
            'valor_actual_4' => $ventanas->get('semanas_4')['current'] ?? 0,
            'ventanas' => $resumen['ventanas'] ?? [],
        ]);
    }

    public function updateAnalisis52124(Request $request)
    {
        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'La tendencia se calcula automaticamente; no se guardaron valores manuales.',
            ]);
        }

        return back()->with('info', 'La tendencia se calcula automaticamente; no se guardaron valores manuales.');
    }

    public function crearLineasPasteurizadora(Request $request)
    {
        try {
            $lineasExistentes = Linea::pluck('nombre')->toArray();
            $lineasNecesarias = $this->pasteurizadoraNombresConfigurados();
            $creadas = [];

            foreach ($lineasNecesarias as $nombre) {
                if (!in_array($nombre, $lineasExistentes)) {
                    $linea = Linea::create([
                        'nombre' => $nombre,
                        'descripcion' => 'Pasteurizadora ' . $nombre,
                        'activo' => true
                    ]);
                    $creadas[] = $nombre;
                }
            }

            return response()->json([
                'success' => true,
                'creadas' => $creadas,
                'message' => count($creadas) . ' lÃ­neas creadas: ' . implode(', ', $creadas)
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    public function apiGetComponentes($linea)
    {
        $linea = $this->resolverLineaPasteurizadora($linea);

        if (!$linea) {
            return response()->json(['success' => false, 'message' => 'Pasteurizadora no encontrada.'], 404);
        }

        return response()->json([
            'success' => true,
            'linea' => $linea->nombre,
            'componentes' => AnalisisPasteurizadora::getComponentesPorLinea($linea->nombre),
            'modulos' => AnalisisPasteurizadora::getModulosPorLinea($linea->nombre),
        ]);
    }

    public function apiGetEstadisticas($linea)
    {
        $linea = $this->resolverLineaPasteurizadora($linea);

        if (!$linea) {
            return response()->json(['success' => false, 'message' => 'Pasteurizadora no encontrada.'], 404);
        }

        $registros = AnalisisPasteurizadora::where('linea_id', $linea->id)
            ->where('resuelto_por_cambio', false)
            ->get();

        return response()->json([
            'success' => true,
            'linea' => $linea->nombre,
            'total' => $registros->count(),
            'buen_estado' => $registros->where('estado', AnalisisPasteurizadora::ESTADO_BUENO)->count(),
            'requiere_revision' => $registros->where('estado', AnalisisPasteurizadora::ESTADO_REQUIERE_REVISION)->count(),
            'desgaste' => $registros->whereIn('estado', AnalisisPasteurizadora::ESTADOS_DESGASTE)->count(),
            'danado' => $registros->whereIn('estado', AnalisisPasteurizadora::estadosDanado())->count(),
            'cambiado' => $registros->where('estado', AnalisisPasteurizadora::ESTADO_CAMBIADO)->count(),
        ]);
    }

    public function apiGetAnalisis52124(Request $request)
    {
        $lineas = $this->getLineasPasteurizadora();
        $tendenciaDanos = app(TendenciaDanosService::class);
        $data = $tendenciaDanos->construirDashboard(
            $lineas,
            TendenciaDanosService::TIPO_PASTEURIZADORAS,
            $tendenciaDanos->ventanas52124()
        );

        return response()->json(['success' => true, 'data' => $data]);
    }

    public function updatePlanAccion(Request $request)
    {
        return app(PlanAccionController::class)->updatePlanAccion($request->merge(['tipo' => 'pasteurizadora']));
    }

    public function createWithLinea($linea)
    {
        $linea = Linea::findOrFail($linea);
        $request = request();

        return $this->renderView('create', $this->buildCreateViewData($linea, $request));
    }

    private function getLineasPasteurizadora()
    {
        return Linea::whereIn('nombre', $this->pasteurizadoraNombresConfigurados())
            ->orderBy('nombre')
            ->get();
    }

    /**
     * @return array{path: string|null, is_reference: bool, base: string, tipo: string|null, total_modulos: int}
     */
    private function resolvePasteurizadoraDiagram(?Linea $linea): array
    {
        $iconoPasteurizadora = 'images/icono_pas.png';
        $diagramasPasteurizadoraBase = 'images/Diagramas-Pasteurizadoras';
        $nombreLinea = $linea?->nombre;
        $configuracion = AnalisisPasteurizadora::getPasteurizadoresConfiguracion();
        $tipo = $nombreLinea ? ($configuracion[$nombreLinea]['tipo'] ?? null) : null;
        $lineaSlug = $nombreLinea ? strtolower(preg_replace('/[^a-z0-9]+/i', '-', $nombreLinea)) : null;
        $lineaCompacta = $nombreLinea ? strtolower(preg_replace('/[^a-z0-9]+/i', '', $nombreLinea)) : null;
        $lineaNumero = $nombreLinea ? preg_replace('/\D+/', '', $nombreLinea) : null;
        $lineaNumeroSimple = $lineaNumero !== null ? ltrim($lineaNumero, '0') : null;
        $lineaNumeroSimple = $lineaNumeroSimple === '' ? '0' : $lineaNumeroSimple;
        $path = null;
        $isReference = false;

        $candidates = array_filter([
            $nombreLinea ? $diagramasPasteurizadoraBase . '/' . $nombreLinea . '.png' : null,
            $nombreLinea ? $diagramasPasteurizadoraBase . '/' . strtolower($nombreLinea) . '.png' : null,
            $lineaSlug ? $diagramasPasteurizadoraBase . '/' . $lineaSlug . '.png' : null,
            $lineaCompacta ? $diagramasPasteurizadoraBase . '/' . $lineaCompacta . '.png' : null,
            $lineaNumero ? $diagramasPasteurizadoraBase . '/linea' . $lineaNumero . '.png' : null,
            $lineaNumero ? $diagramasPasteurizadoraBase . '/linea-' . $lineaNumero . '.png' : null,
            $lineaNumeroSimple ? $diagramasPasteurizadoraBase . '/linea' . $lineaNumeroSimple . '.png' : null,
            $lineaNumeroSimple ? $diagramasPasteurizadoraBase . '/linea-' . $lineaNumeroSimple . '.png' : null,
            $nombreLinea ? $diagramasPasteurizadoraBase . '/' . $nombreLinea . '.jpg' : null,
            $lineaSlug ? $diagramasPasteurizadoraBase . '/' . $lineaSlug . '.jpg' : null,
            $lineaNumero ? $diagramasPasteurizadoraBase . '/linea' . $lineaNumero . '.jpg' : null,
            $lineaNumero ? $diagramasPasteurizadoraBase . '/linea-' . $lineaNumero . '.jpg' : null,
            $lineaNumeroSimple ? $diagramasPasteurizadoraBase . '/linea' . $lineaNumeroSimple . '.jpg' : null,
            $lineaNumeroSimple ? $diagramasPasteurizadoraBase . '/linea-' . $lineaNumeroSimple . '.jpg' : null,
            $tipo ? $diagramasPasteurizadoraBase . '/' . $tipo . '.png' : null,
            $tipo ? $diagramasPasteurizadoraBase . '/pasteurizadora-' . $tipo . '.png' : null,
            $tipo ? $diagramasPasteurizadoraBase . '/diagrama-' . $tipo . '.png' : null,
            $diagramasPasteurizadoraBase . '/diagramapas.png',
            $diagramasPasteurizadoraBase . '/diagrama-pasteurizadora.png',
            $diagramasPasteurizadoraBase . '/pasteurizadora.png',
        ]);

        foreach ($candidates as $candidate) {
            if (file_exists(public_path($candidate))) {
                $path = $candidate;
                break;
            }
        }

        if (!$path && file_exists(public_path($iconoPasteurizadora))) {
            $path = $iconoPasteurizadora;
            $isReference = true;
        }

        return [
            'path' => $path,
            'is_reference' => $isReference,
            'base' => $diagramasPasteurizadoraBase,
            'tipo' => $tipo,
            'total_modulos' => $nombreLinea ? AnalisisPasteurizadora::getModulosPorLinea($nombreLinea) : 0,
        ];
    }

    private function resolverLineaPasteurizadora($linea): ?Linea
    {
        return Linea::whereIn('nombre', $this->pasteurizadoraNombresConfigurados())
            ->where(function ($query) use ($linea) {
                $query->where('id', $linea)
                    ->orWhere('nombre', $linea);
            })
            ->first();
    }

    private function getAnalisisPasteurizadoraParaExportar(Request $request)
    {
        return $this->getConsultaAnalisisPasteurizadoraParaExportar($request)->get();
    }

    private function getConsultaAnalisisPasteurizadoraParaExportar(Request $request): \Illuminate\Database\Eloquent\Builder
    {
        $lineaIds = $this->getLineasPasteurizadora()->pluck('id');

        return $this->analisisQuery()
            ->with(['linea', 'usuario'])
            ->whereIn('linea_id', $lineaIds)
            ->when($request->filled('linea_id') && $request->linea_id !== 'todas', fn ($query) => $query->where('linea_id', $request->linea_id))
            ->when($request->filled('modulo'), fn ($query) => $query->where('modulo', $request->modulo))
            ->when($request->filled('componente'), fn ($query) => $query->where('componente', $request->componente))
            ->when($request->filled('estado'), fn ($query) => $query->where('estado', AnalisisPasteurizadora::normalizarEstado($request->estado)))
            ->when($request->filled('fecha_inicio'), fn ($query) => $query->whereDate('fecha_analisis', '>=', $request->fecha_inicio))
            ->when($request->filled('fecha_fin'), fn ($query) => $query->whereDate('fecha_analisis', '<=', $request->fecha_fin))
            ->latest('fecha_analisis')
            ->latest('created_at');
    }

    private function renderAnalisisPasteurizadoraPdf($analisis): string
    {
        $rows = $analisis->map(function ($item) {
            return '<tr>'
                . '<td>' . e($item->fecha_analisis?->format('d/m/Y')) . '</td>'
                . '<td>' . e($item->linea->nombre ?? '') . '</td>'
                . '<td>' . e($item->modulo) . '</td>'
                . '<td>' . e($item->nivel) . '</td>'
                . '<td>' . e($item->lado) . '</td>'
                . '<td>' . e($item->componente_nombre) . '</td>'
                . '<td>' . e($item->estado) . '</td>'
                . '<td>' . e($item->numero_orden) . '</td>'
                . '<td>' . e($item->actividad) . '</td>'
                . '<td>' . e(implode(', ', $item->componentes_revisados_lista)) . '</td>'
                . '</tr>';
        })->implode('');

        return '<!doctype html><html><head><meta charset="utf-8"><title>Analisis Pasteurizadora</title></head><body>'
            . '<h1>Analisis Pasteurizadora</h1>'
            . '<table width="100%" border="1" cellspacing="0" cellpadding="4">'
            . '<thead><tr><th>Fecha</th><th>Pasteurizadora</th><th>Modulo</th><th>Nivel</th><th>Lado</th><th>Componente</th><th>Estado</th><th>Orden</th><th>Actividad</th><th>Numeros de componentes</th></tr></thead>'
            . '<tbody>' . $rows . '</tbody>'
            . '</table></body></html>';
    }

    private function formatearTendencia52124(?float $variacion): ?string
    {
        if ($variacion === null) {
            return null;
        }

        if ($variacion > 0) {
            return '<span class="trend-up">+' . number_format($variacion, 2) . '</span>';
        }

        if ($variacion < 0) {
            return '<span class="trend-down">' . number_format($variacion, 2) . '</span>';
        }

        return '<span class="trend-neutral">0.00</span>';
    }

    private function buildSeguimientoPasteurizadora($lineas): array
    {
        $lineas = collect($lineas)->filter();
        $lineaIds = $lineas->pluck('id')->all();

        if (empty($lineaIds)) {
            return [];
        }

        $registrosPorLinea = $this->analisisQuery()
            ->with('usuario')
            ->whereIn('linea_id', $lineaIds)
            ->where('resuelto_por_cambio', false)
            ->orderBy('fecha_analisis')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $registrosQuickPorLinea = $registrosPorLinea
            ->filter(fn (AnalisisPasteurizadora $registro) => $registro->es_registro_quick)
            ->groupBy('linea_id');
        $registrosPorLinea = $registrosPorLinea->groupBy('linea_id');

        $seguimiento = [];

        foreach ($lineas as $linea) {
            $componentes = AnalisisPasteurizadora::getComponentesPorLinea($linea->nombre);
            $totalModulos = AnalisisPasteurizadora::getModulosPorLinea($linea->nombre);
            $registrosLinea = $registrosQuickPorLinea->get($linea->id, collect());
            $registrosIndicadoresLinea = $registrosPorLinea->get($linea->id, collect());
            $modulos = [];
            $celdasTotales = 0;
            $celdasCompletadas = 0;

            for ($modulo = 1; $modulo <= $totalModulos; $modulo++) {
                $componentesModulo = 0;
                $componentesCompletados = 0;

                foreach ($componentes as $codigo => $config) {
                    if (
                        AnalisisPasteurizadora::esBrazoTorsion($codigo)
                        && $modulo > AnalisisPasteurizadora::getCantidadBrazosTorsionPorLinea($linea->nombre)
                    ) {
                        continue;
                    }

                    $totalComponentes = (int) ($config['cantidad'] ?? 0);
                    $registrosComponente = $registrosLinea
                        ->where('modulo', $modulo)
                        ->where('componente', $codigo)
                        ->values();
                    $registrosIndicadoresComponente = $registrosIndicadoresLinea
                        ->where('modulo', $modulo)
                        ->where('componente', $codigo)
                        ->values();
                    $resumenCiclo = AnalisisPasteurizadora::buildResumenCicloComponenteFromCollection(
                        $registrosComponente,
                        $totalComponentes,
                        AnalisisPasteurizadora::getAlcanceRevisionPorLineaYComponente($linea->nombre, $codigo)
                    );
                    $estadoVisible = $resumenCiclo['resumen_visible'];
                    $completado = (bool) ($estadoVisible['completado'] ?? false);
                    $estadoPorNivel = $estadoVisible['estado_por_nivel'] ?? [];
                    $siguienteRevision = $estadoVisible['siguiente_revision']
                        ?? [
                            'nivel' => AnalisisPasteurizadora::NIVELES[0] ?? null,
                            'lado' => AnalisisPasteurizadora::LADOS[0] ?? null,
                        ];

                    $componentesModulo++;
                    $celdasTotales++;

                    if ($completado) {
                        $componentesCompletados++;
                        $celdasCompletadas++;
                    }

                    $seguimiento[$linea->id]['celdas'][$modulo][$codigo] = [
                        'completado' => $completado,
                        'estado_por_nivel' => $estadoPorNivel,
                        'siguiente_revision' => $siguienteRevision,
                        'registros_visibles' => $resumenCiclo['registros_visibles'],
                        'registros_actuales' => $resumenCiclo['registros_actuales'],
                        'indicadores_activos' => AnalisisPasteurizadora::getIndicadoresActivos(
                            $registrosIndicadoresComponente,
                            $linea->nombre,
                            $codigo
                        ),
                        'tiene_ciclo_activo' => $resumenCiclo['tiene_ciclo_activo'],
                        'tiene_ciclo_completado' => $resumenCiclo['tiene_ciclo_completado'],
                    ];
                }

                $modulos[$modulo] = [
                    'total' => $componentesModulo,
                    'completados' => $componentesCompletados,
                    'completado' => $componentesModulo > 0 && $componentesCompletados === $componentesModulo,
                ];
            }

            $seguimiento[$linea->id]['resumen'] = [
                'total' => $celdasTotales,
                'completados' => $celdasCompletadas,
                'pendientes' => max(0, $celdasTotales - $celdasCompletadas),
                'porcentaje' => $celdasTotales > 0 ? round(($celdasCompletadas / $celdasTotales) * 100) : 0,
                'completado' => $celdasTotales > 0 && $celdasCompletadas === $celdasTotales,
            ];
            $seguimiento[$linea->id]['modulos'] = $modulos;
        }

        return $seguimiento;
    }

    private function buildCreateViewData(Linea $linea, Request $request, bool $modoQuick = false): array
    {
        return array_merge([
            'linea' => $linea,
            'fechaSugerida' => $request->get('fecha', date('Y-m-d')),
            'modoQuick' => $modoQuick,
        ], $this->resolveRevisionContext(
            $linea,
            $request->get('modulo'),
            $request->get('componente'),
            $request->get('lado'),
            $request->get('nivel'),
        ));
    }

    private function resolveRevisionContext(Linea $linea, $modulo, $componente, $lado, $nivel): array
    {
        $revisionContext = new \App\Support\PasteurizadoraRevisionContext($linea);
        $resolved = AnalisisPasteurizadora::resolveComponentePorLinea($linea->nombre, $componente);
        $componenteKey = $resolved['key'] ?? $componente;
        $componentConfig = $resolved['config'] ?? null;
        $siguienteRevision = null;
        $estadoRevision = [];
        $effectiveNivel = $nivel;
        $effectiveLado = $lado;
        $componentesPendientes = 0;
        $cantidadComponentesRevisados = 0;
        $componentesYaRevisados = [];
        $registrosYaRealizados = collect();
        $ladosPendientes = [];

        if ($modulo && $componenteKey && $componentConfig) {
            if (!AnalisisPasteurizadora::requiereLado($linea->nombre, $componenteKey)) {
                $effectiveLado = null;
            }

            $estadoRevision = AnalisisPasteurizadora::getEstadoRevision($linea->id, $modulo, $componenteKey, null, $this->currentArea(), AnalisisPasteurizadora::TIPO_REGISTRO_QUICK, $revisionContext);
            $siguienteRevision = AnalisisPasteurizadora::getSiguienteRevisionContexto($linea->id, $modulo, $componenteKey, $nivel, $lado, $this->currentArea(), AnalisisPasteurizadora::TIPO_REGISTRO_QUICK, $revisionContext);
            $effectiveNivel = $effectiveNivel ?: ($siguienteRevision['nivel'] ?? null);
            $effectiveLado = $effectiveLado ?: ($siguienteRevision['lado'] ?? null);

            $componentesYaRevisados = AnalisisPasteurizadora::getComponentesBloqueadosSeguimiento(
                $linea->id,
                $modulo,
                $componenteKey,
                $effectiveLado,
                $effectiveNivel,
                null,
                $this->currentArea(),
                $revisionContext
            );
            $registrosYaRealizados = $this->analisisQuery()
                ->quick()
                ->with('usuario')
                ->where('linea_id', $linea->id)
                ->where('modulo', $modulo)
                ->where('componente', $componenteKey)
                ->when($effectiveLado, fn ($query) => $query->where('lado', $effectiveLado))
                ->when($effectiveNivel, fn ($query) => $query->where('nivel', $effectiveNivel))
                ->latest('fecha_analisis')
                ->latest('created_at')
                ->get();
            $componentesDisponibles = AnalisisPasteurizadora::getComponentesDisponiblesSeguimiento(
                $linea->id,
                $modulo,
                $componenteKey,
                $effectiveLado,
                $effectiveNivel,
                null,
                $this->currentArea(),
                $revisionContext
            );
            $componentesPendientes = count($componentesDisponibles);
            $cantidadComponentesRevisados = count($componentesYaRevisados);
            $ladosPendientes = $effectiveNivel
                ? AnalisisPasteurizadora::getLadosPendientes($linea->id, $modulo, $componenteKey, $effectiveNivel, $this->currentArea(), AnalisisPasteurizadora::TIPO_REGISTRO_QUICK, $revisionContext)
                : [];
        }

        return [
            'modulo' => $modulo,
            'componente' => $componenteKey,
            'componenteKey' => $componenteKey,
            'nivel' => $effectiveNivel,
            'lado' => $effectiveLado,
            'totalComponentes' => $componentConfig['cantidad'] ?? 0,
            'componentesPendientes' => $componentesPendientes,
            'cantidadComponentesRevisados' => $cantidadComponentesRevisados,
            'componentesYaRevisados' => $componentesYaRevisados,
            'registrosYaRealizados' => $registrosYaRealizados,
            'ladosPendientes' => $ladosPendientes,
            'nombreComponente' => $componentConfig['nombre'] ?? $componente,
            'estadoRevision' => $estadoRevision,
            'siguienteRevision' => $siguienteRevision,
        ];
    }

    private function resolverSeleccionAnalisisNormal(
        Request $request,
        Linea $linea,
        array $contexto
    ): array {
        $resolved = AnalisisPasteurizadora::resolveComponentePorLinea($linea->nombre, $contexto['componente'] ?? null);

        if (!$resolved) {
            throw ValidationException::withMessages([
                'componente' => 'Seleccione un componente valido para la linea seleccionada.',
            ]);
        }

        $componente = $resolved['key'];
        $totalComponentes = (int) ($resolved['config']['cantidad'] ?? 0);
        $modulo = (int) ($contexto['modulo'] ?? 0);
        $totalModulos = AnalisisPasteurizadora::getModulosPorLinea($linea->nombre);

        if ($totalComponentes <= 0) {
            throw ValidationException::withMessages([
                'componente' => 'El componente seleccionado no tiene piezas configuradas para esta linea.',
            ]);
        }

        if ($modulo < 1 || $modulo > $totalModulos) {
            throw ValidationException::withMessages([
                'modulo' => 'Seleccione un modulo valido para la linea seleccionada.',
            ]);
        }

        if (AnalisisPasteurizadora::esBrazoTorsion($componente)) {
            $ultimoModuloConBrazo = AnalisisPasteurizadora::getCantidadBrazosTorsionPorLinea($linea->nombre);

            if ($modulo < 1 || $modulo > $ultimoModuloConBrazo) {
                throw ValidationException::withMessages([
                    'modulo' => 'El Brazo de Torsion solo aplica del modulo 1 al ' . $ultimoModuloConBrazo . '. El ultimo modulo no tiene brazo.',
                ]);
            }
        }

        if (AnalisisPasteurizadora::esBrazoTorsion($componente) || $totalComponentes === 1) {
            $componentesSeleccionados = AnalisisPasteurizadora::getNumerosComponentesPorModulo($linea->nombre, $componente, $modulo);
        } else {
            $componentesSeleccionados = $this->validarNumerosComponentes(
                $request->input('componentes_revisados', []), $linea, $componente, $modulo
            );

            if (empty($componentesSeleccionados)) {
                $numeroComponente = $contexto['numero_componente'] ?? $request->input('numero_componente');
                $numeroComponente = is_numeric($numeroComponente) ? (int) $numeroComponente : null;

                if (!$numeroComponente) {
                    throw ValidationException::withMessages([
                        'componentes_revisados' => 'Debe seleccionar al menos un componente revisado.',
                        'numero_componente' => 'Seleccione el numero especifico del componente analizado.',
                    ]);
                }

                if (!in_array($numeroComponente, AnalisisPasteurizadora::getNumerosComponentesPorModulo($linea->nombre, $componente, $modulo), true)) {
                    throw ValidationException::withMessages([
                        'componentes_revisados' => 'La seleccion incluye componentes fuera del rango permitido.',
                        'numero_componente' => 'Seleccione un numero de componente valido para la configuracion actual.',
                    ]);
                }

                $componentesSeleccionados = [$numeroComponente];
            }
        }

        return [
            'componente' => $componente,
            'componentes_revisados' => $componentesSeleccionados,
            'total_componentes' => $totalComponentes,
            'brazos_torsion' => AnalisisPasteurizadora::esBrazoTorsion($componente) ? $componentesSeleccionados : null,
            'total_brazos_torsion' => AnalisisPasteurizadora::esBrazoTorsion($componente)
                ? AnalisisPasteurizadora::getCantidadBrazosTorsionPorLinea($linea->nombre)
                : null,
        ];
    }

    private function resolverSeleccionComponentesRevisionLibre(
        Request $request,
        Linea $linea,
        array $contexto
    ): array {
        $resolved = AnalisisPasteurizadora::resolveComponentePorLinea($linea->nombre, $contexto['componente'] ?? null);

        if (!$resolved) {
            throw ValidationException::withMessages([
                'componente' => 'Seleccione un componente valido para la linea seleccionada.',
            ]);
        }

        $componente = $resolved['key'];
        $totalComponentes = (int) ($resolved['config']['cantidad'] ?? 0);
        $modulo = (int) ($contexto['modulo'] ?? 0);
        $totalModulos = AnalisisPasteurizadora::getModulosPorLinea($linea->nombre);

        if ($totalComponentes <= 0) {
            throw ValidationException::withMessages([
                'componente' => 'El componente seleccionado no tiene piezas configuradas para esta linea.',
            ]);
        }

        if ($modulo < 1 || $modulo > $totalModulos) {
            throw ValidationException::withMessages([
                'modulo' => 'Seleccione un modulo valido para la linea seleccionada.',
            ]);
        }

        if (AnalisisPasteurizadora::esBrazoTorsion($componente)) {
            $ultimoModuloConBrazo = AnalisisPasteurizadora::getCantidadBrazosTorsionPorLinea($linea->nombre);

            if ($modulo < 1 || $modulo > $ultimoModuloConBrazo) {
                throw ValidationException::withMessages([
                    'modulo' => 'El Brazo de Torsion solo aplica del modulo 1 al ' . $ultimoModuloConBrazo . '. El ultimo modulo no tiene brazo.',
                ]);
            }
        }

        if (AnalisisPasteurizadora::esBrazoTorsion($componente) || $totalComponentes === 1) {
            $componentesSeleccionados = AnalisisPasteurizadora::getNumerosComponentesPorModulo($linea->nombre, $componente, $modulo);
        } else {
            $componentesSeleccionados = $this->validarNumerosComponentes(
                $request->input('componentes_revisados', []), $linea, $componente, $modulo
            );

            if (empty($componentesSeleccionados)) {
                throw ValidationException::withMessages([
                    'componentes_revisados' => 'Debe seleccionar al menos un componente revisado.',
                ]);
            }
        }

        return [
            'componente' => $componente,
            'componentes_revisados' => $componentesSeleccionados,
            'total_componentes' => $totalComponentes,
            'brazos_torsion' => AnalisisPasteurizadora::esBrazoTorsion($componente) ? $componentesSeleccionados : null,
            'total_brazos_torsion' => AnalisisPasteurizadora::esBrazoTorsion($componente)
                ? AnalisisPasteurizadora::getCantidadBrazosTorsionPorLinea($linea->nombre)
                : null,
        ];
    }

    private function resolverSeleccionComponentesRevisados(
        Request $request,
        Linea $linea,
        array $contexto,
        ?AnalisisPasteurizadora $analisisActual = null
    ): array {
        $resolved = AnalisisPasteurizadora::resolveComponentePorLinea($linea->nombre, $contexto['componente'] ?? null);

        if (!$resolved) {
            throw ValidationException::withMessages([
                'componente' => 'Seleccione un componente valido para la linea seleccionada.',
            ]);
        }

        $componente = $resolved['key'];
        $totalComponentes = (int) ($resolved['config']['cantidad'] ?? 0);
        $modulo = (int) ($contexto['modulo'] ?? 0);
        $totalModulos = AnalisisPasteurizadora::getModulosPorLinea($linea->nombre);

        if ($modulo < 1 || $modulo > $totalModulos) {
            throw ValidationException::withMessages([
                'modulo' => 'Seleccione un modulo valido para la linea seleccionada.',
            ]);
        }

        if (AnalisisPasteurizadora::esBrazoTorsion($componente)) {
            $ultimoModuloConBrazo = AnalisisPasteurizadora::getCantidadBrazosTorsionPorLinea($linea->nombre);

            if ($modulo < 1 || $modulo > $ultimoModuloConBrazo) {
                throw ValidationException::withMessages([
                    'modulo' => 'El Brazo de Torsion solo aplica del modulo 1 al ' . $ultimoModuloConBrazo . '. El ultimo modulo no tiene brazo.',
                ]);
            }
        }

        $componentesSeleccionados = $this->validarNumerosComponentes(
            $request->input('componentes_revisados', []), $linea, $componente, $modulo
        );

        if (AnalisisPasteurizadora::esBrazoTorsion($componente)) {
            $componentesSeleccionados = [1];
        }

        $componentesDisponibles = AnalisisPasteurizadora::getComponentesDisponiblesSeguimiento(
            $linea->id,
            $contexto['modulo'],
            $componente,
            $contexto['lado'] ?? null,
            $contexto['nivel'] ?? null,
            $analisisActual?->id,
            $this->currentArea()
        );

        if (empty($componentesDisponibles)) {
            throw ValidationException::withMessages([
                'componentes_revisados' => 'Todos los componentes de esta seleccion ya fueron revisados.',
            ]);
        }

        if (empty($componentesSeleccionados)) {
            throw ValidationException::withMessages([
                'componentes_revisados' => 'Debe seleccionar al menos un componente revisado.',
            ]);
        }

        $seleccionInvalida = array_values(array_diff($componentesSeleccionados, $componentesDisponibles));

        if (!empty($seleccionInvalida)) {
            throw ValidationException::withMessages([
                'componentes_revisados' => 'La seleccion incluye componentes ya revisados o fuera del rango permitido.',
            ]);
        }

        return [
            'componente' => $componente,
            'componentes_revisados' => $componentesSeleccionados,
            'total_componentes' => $totalComponentes,
            'brazos_torsion' => AnalisisPasteurizadora::esBrazoTorsion($componente) ? $componentesSeleccionados : null,
            'total_brazos_torsion' => AnalisisPasteurizadora::esBrazoTorsion($componente)
                ? AnalisisPasteurizadora::getCantidadBrazosTorsionPorLinea($linea->nombre)
                : null,
        ];
    }

    private function sincronizarHistoricoRevisados(AnalisisPasteurizadora $analisis, ?string $componente = null): void
    {
        $analisis->loadMissing('linea');

        if (!$analisis->linea) {
            return;
        }

        HistoricoRevisados::actualizarDesdePasteurizadora(
            $analisis->linea,
            $componente ?: $analisis->componente,
            $analisis->area ?: $this->currentArea()
        );
    }

    private function validarNumerosComponentes($value, Linea $linea, string $componente, int $modulo): array
    {
        try {
            return PasteurizadoraNumeracion::validarSeleccion($value, $linea->nombre, $componente, $modulo);
        } catch (\InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['componentes_revisados' => $exception->getMessage()]);
        }
    }
}
