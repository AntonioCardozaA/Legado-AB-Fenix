<?php

namespace App\Models;

use App\Models\Concerns\UppercasesActividad;
use App\Support\PasteurizadoraNumeracion;
use App\Support\PasteurizadoraRevisionContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Collection;
use Carbon\Carbon;

class AnalisisPasteurizadora extends Model
{
    use HasFactory, SoftDeletes, UppercasesActividad;

    protected $table = 'analisis_pasteurizadora';

    protected $attributes = ['numeracion_version' => 2];

    protected $fillable = [
        'area',
        'numeracion_version',
        'tipo_registro',
        'linea_id',
        'modulo',
        'nivel',
        'componente',
        'lado',
        'fecha_inicio',
        'fecha_fin',
        'fecha_analisis',
        'numero_orden',
        'estado',
        'actividad',
        'responsable',
        'usuario_id',
        'observaciones',
        'evidencia_fotos',
        'cantidad_componentes_revisados',
        'componentes_revisados',
        'total_componentes',
        'brazos_torsion',
        'total_brazos_torsion',
        'valor_anterior_52',
        'valor_actual_52',
        'valor_anterior_12',
        'valor_actual_12',
        'valor_anterior_4',
        'valor_actual_4',
        'plan_accion_pcm1',
        'plan_accion_pcm2',
        'plan_accion_pcm3',
        'plan_accion_pcm4',
        'resuelto_por_cambio',
        'fecha_resolucion',
        'nota_resolucion',
        'id_registro_que_resolvio',
    ];

    protected $casts = [
        'area' => 'string',
        'numeracion_version' => 'integer',
        'tipo_registro' => 'string',
        'fecha_inicio' => 'date',
        'fecha_fin' => 'date',
        'fecha_analisis' => 'date',
        'evidencia_fotos' => 'array',
        'cantidad_componentes_revisados' => 'integer',
        'componentes_revisados' => 'array',
        'total_componentes' => 'integer',
        'brazos_torsion' => 'array',
        'total_brazos_torsion' => 'integer',
        'plan_accion_pcm1' => 'array',
        'plan_accion_pcm2' => 'array',
        'plan_accion_pcm3' => 'array',
        'plan_accion_pcm4' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
        'resuelto_por_cambio' => 'boolean',
        'fecha_resolucion' => 'datetime',
        'id_registro_que_resolvio' => 'integer',
    ];

    // ============================================================
    // CONFIGURACIÃ“N DE PASTEURIZADORES
    // ============================================================

    public const AREA_MECANICA = 'mecanica';
    public const AREA_CENTRAL_HIDRAULICA = 'central_hidraulica';
    public const DEFAULT_AREA_GLOBAL_SCOPE = 'analisis_pasteurizadora_area_mecanica_default';
    public const TIPO_REGISTRO_QUICK = 'quick';
    public const TIPO_REGISTRO_NORMAL = 'normal';
    public const TIPOS_REGISTRO = [
        self::TIPO_REGISTRO_QUICK,
        self::TIPO_REGISTRO_NORMAL,
    ];
    public const COMPONENTE_VIGAS_FIJAS = 'VIGAS_FIJAS';
    public const COMPONENTE_REGLILLAS = 'REGLILLAS';
    public const COMPONENTE_EXCENTRICOS = 'EXCENTRICOS';

    public const COMPONENTES_LUBRICADOR = [
        self::COMPONENTE_EXCENTRICOS => 'Excentricos',
        'ANILLAS' => 'Anillas (Ventanas-Cortinas)',
        'RODAJAS' => 'Rodajas',
        'PISTAS' => 'Pistas',
    ];

    public const ALCANCE_REVISION_NIVEL_LADO = 'nivel_lado';
    public const ALCANCE_REVISION_NIVEL = 'nivel';
    public const ALCANCE_REVISION_MODULO = 'modulo';

    const PASTEURIZADORES = [
        'P-03' => ['tipo' => 'sencillo', 'modulos' => 9],
        'P-04' => ['tipo' => 'sencillo', 'modulos' => 13],
        'P-05' => ['tipo' => 'sencillo', 'modulos' => 9],
        'P-06' => ['tipo' => 'doble', 'modulos' => 16],
        'P-07' => ['tipo' => 'doble', 'modulos' => 16],
        'P-08' => ['tipo' => 'sencillo', 'modulos' => 9],
        'P-09' => ['tipo' => 'sencillo', 'modulos' => 9],
        'P-10' => ['tipo' => 'sencillo', 'modulos' => 9],
        'P-11' => ['tipo' => 'doble', 'modulos' => 16],
        'P-12' => ['tipo' => 'sencillo', 'modulos' => 9],
        'P-13' => ['tipo' => 'sencillo', 'modulos' => 9],
        'P-14' => ['tipo' => 'sencillo', 'modulos' => 9],
    ];

    const REGLILLAS_POR_LINEA = [
        'P-03' => 10,
        'P-04' => 12,
        'P-05' => 10,
        'P-06' => 10,
        'P-07' => 12,
        'P-08' => 10,
        'P-09' => 10,
        'P-10' => 10,
        'P-11' => 12,
        'P-12' => 10,
        'P-13' => 10,
        'P-14' => 10,
    ];

    const COMPONENTE_BRAZO_TORSION = 'BRAZO_TORSION';

    const COMPONENTES_SENCILLOS = [
        'ANILLAS' => ['nombre' => 'Anillas (Ventanas-Cortinas)', 'cantidad' => 3],
        self::COMPONENTE_EXCENTRICOS => ['nombre' => 'Excéntricos', 'cantidad' => 2],
        'PISTAS' => ['nombre' => 'Pistas', 'cantidad' => 2],
        'VIGAS_FIJAS' => ['nombre' => 'Vigas Fijas', 'cantidad' => 4],
        'VIGA_MOVIMIENTO' => ['nombre' => 'Viga de Movimiento', 'cantidad' => 1],
        'PLACAS_PERNO' => ['nombre' => 'Placas Perno', 'cantidad' => 3],
        'ESPARRAGOS' => ['nombre' => 'Esparragos', 'cantidad' => 2],

    ];

    const COMPONENTES_DOBLES = [
        'ANILLAS' => ['nombre' => 'Anillas (Ventanas-Cortinas)', 'cantidad' => 5],
        self::COMPONENTE_EXCENTRICOS => ['nombre' => 'Excéntricos', 'cantidad' => 2],
        'RODAJAS' => ['nombre' => 'Rodajas', 'cantidad' => 2],
        'PLACAS_PERNO' => ['nombre' => 'Placas Perno', 'cantidad' => 5],
        'VIGAS_MOVIMIENTO' => ['nombre' => 'Vigas de Movimiento', 'cantidad' => 2],
        'VIGAS_FIJAS' => ['nombre' => 'Viga Fija', 'cantidad' => 1],
        'PISTAS' => ['nombre' => 'Pistas', 'cantidad' => 4],
        'ESPARRAGOS' => ['nombre' => 'Esparragos', 'cantidad' => 4],
    ];

    const LADOS = ['VAPOR', 'PASILLO'];
    const NIVELES = ['SUPERIOR', 'INFERIOR'];
    const ESTADO_BUENO = 'Buen estado';
    const ESTADO_REQUIERE_REVISION = 'Requiere revisión';
    const ESTADOS_DESGASTE = ['Desgaste moderado', 'Desgaste severo'];
    const ESTADO_DANADO = 'Dañado - Requiere cambio';
    const ESTADO_CAMBIADO = 'Cambiado';
    const ESTADOS_DANADO_COMPATIBLES = [
        'Dañado - Requiere cambio',
        'Danado - Requiere cambio',
        'DaÃ±ado - Requiere cambio',
        'DaÃƒÂ±ado - Requiere cambio',
    ];
    const ESTADOS = [
        self::ESTADO_BUENO,
        self::ESTADO_REQUIERE_REVISION,
        'Desgaste moderado',
        'Desgaste severo',
        self::ESTADO_DANADO,
        self::ESTADO_CAMBIADO,
    ];

    // ============================================================
    // MÃ‰TODOS DE CONFIGURACIÃ“N
    // ============================================================

    public static function getComponentesPorLinea($lineaNombre)
    {
        $tipo = self::PASTEURIZADORES[$lineaNombre]['tipo'] ?? null;
        $componentes = [];

        if ($tipo === 'sencillo') {
            $componentes = self::COMPONENTES_SENCILLOS;
        } elseif ($tipo === 'doble') {
            $componentes = self::COMPONENTES_DOBLES;
        }

        if (empty($componentes)) {
            return [];
        }

        $cantidadReglillas = self::getCantidadReglillasPorLinea($lineaNombre);
        if ($cantidadReglillas > 0) {
            $componentes['REGLILLAS'] = [
                'nombre' => 'Reglillas / Camillas',
                'cantidad' => $cantidadReglillas,
            ];
        }

        return self::withBrazoTorsion($componentes, $lineaNombre);
    }

    public static function getPasteurizadoresConfiguracion(): array
    {
        return self::PASTEURIZADORES;
    }

    public static function estadosDanado(): array
    {
        return self::ESTADOS_DANADO_COMPATIBLES;
    }

    public static function getEstadoOpciones(): array
    {
        return [
            self::ESTADO_BUENO => '✅ Buen estado',
            self::ESTADO_REQUIERE_REVISION => '🔧 Requiere revisión',
            'Desgaste moderado' => '⚠️ Desgaste moderado',
            'Desgaste severo' => '⚠️ Desgaste severo',
            self::ESTADO_DANADO => '❌ Dañado - Requiere cambio',
            self::ESTADO_CAMBIADO => '🔄 Cambiado',
        ];
    }

    public static function esEstadoBueno(?string $estado): bool
    {
        return $estado === self::ESTADO_BUENO;
    }

    public static function esEstadoRequiereRevision(?string $estado): bool
    {
        return $estado === self::ESTADO_REQUIERE_REVISION;
    }

    public static function esEstadoDesgaste(?string $estado): bool
    {
        return in_array($estado, self::ESTADOS_DESGASTE, true);
    }

    public static function esEstadoDanado(?string $estado): bool
    {
        return in_array($estado, self::ESTADOS_DANADO_COMPATIBLES, true);
    }

    public static function esEstadoCambiado(?string $estado): bool
    {
        return $estado === self::ESTADO_CAMBIADO;
    }

    public static function estadosSeguimientoReinspeccion(): array
    {
        return array_values(array_unique(array_merge([
            self::ESTADO_REQUIERE_REVISION,
            ...self::ESTADOS_DESGASTE,
        ], self::estadosDanado())));
    }

    public static function esEstadoSeguimientoReinspeccion(?string $estado): bool
    {
        $estado = self::normalizarEstado($estado);

        return self::esEstadoRequiereRevision($estado)
            || self::esEstadoDesgaste($estado)
            || self::esEstadoDanado($estado);
    }

    public static function normalizarEstado($estado): string
    {
        $estado = trim((string) $estado);

        if (in_array($estado, self::ESTADOS_DANADO_COMPATIBLES, true)) {
            return self::ESTADO_DANADO;
        }

        return $estado;
    }

    public static function normalizarArea(?string $area): string
    {
        return $area === self::AREA_CENTRAL_HIDRAULICA
            ? self::AREA_CENTRAL_HIDRAULICA
            : self::AREA_MECANICA;
    }

    public static function normalizarTipoRegistro(?string $tipoRegistro): string
    {
        return in_array($tipoRegistro, self::TIPOS_REGISTRO, true)
            ? $tipoRegistro
            : self::TIPO_REGISTRO_QUICK;
    }

    public function scopeForArea($query, ?string $area = null)
    {
        $area = self::normalizarArea($area);
        $query->withoutGlobalScope(self::DEFAULT_AREA_GLOBAL_SCOPE);

        if ($area === self::AREA_MECANICA) {
            return $query->where(function ($subQuery) {
                $subQuery->where('area', self::AREA_MECANICA)
                    ->orWhereNull('area');
            });
        }

        return $query->where('area', $area);
    }

    public static function queryForArea(?string $area = null)
    {
        return self::query()->forArea($area ?? self::AREA_MECANICA);
    }

    public static function getCantidadReglillasPorLinea($lineaNombre): int
    {
        return self::REGLILLAS_POR_LINEA[$lineaNombre] ?? 0;
    }

    public static function getTipoPasteurizador($lineaNombre): ?string
    {
        return self::PASTEURIZADORES[$lineaNombre]['tipo'] ?? null;
    }

    public static function esPasteurizadorSencillo($lineaNombre): bool
    {
        return self::getTipoPasteurizador($lineaNombre) === 'sencillo';
    }

    public static function esVigasFijasSencillo($lineaNombre, $componente): bool
    {
        return self::esPasteurizadorSencillo($lineaNombre)
            && self::normalizarCodigoComponente($componente) === self::COMPONENTE_VIGAS_FIJAS;
    }

    public static function esReglillas($componente): bool
    {
        return self::normalizarCodigoComponente($componente) === self::COMPONENTE_REGLILLAS;
    }

    public static function usaRevisionPorModuloCompleto($lineaNombre, $componente): bool
    {
        return false;
    }

    public static function usaRevisionPorNivelCompleto($componente): bool
    {
        return in_array(self::normalizarCodigoComponente($componente), [
            self::COMPONENTE_REGLILLAS,
            self::COMPONENTE_VIGAS_FIJAS,
        ], true);
    }

    public static function requiereLado($lineaNombre, $componente): bool
    {
        return !self::usaRevisionPorModuloCompleto($lineaNombre, $componente)
            && !self::usaRevisionPorNivelCompleto($componente);
    }

    public static function getAlcanceRevisionPorLineaYComponente($lineaNombre, $componente): string
    {
        if (self::usaRevisionPorNivelCompleto($componente)) {
            return self::ALCANCE_REVISION_NIVEL;
        }

        if (self::usaRevisionPorModuloCompleto($lineaNombre, $componente)) {
            return self::ALCANCE_REVISION_MODULO;
        }

        return self::ALCANCE_REVISION_NIVEL_LADO;
    }

    public static function getCantidadBrazosTorsionPorLinea($lineaNombre): int
    {
        return max(0, self::getModulosPorLinea($lineaNombre) - 1);
    }

    public static function esBrazoTorsion($componente): bool
    {
        return strtoupper((string) $componente) === self::COMPONENTE_BRAZO_TORSION;
    }

    public static function getModuloCorrespondienteBrazoTorsion(int $brazo): int
    {
        return $brazo;
    }

    private static function withBrazoTorsion(array $componentes, $lineaNombre): array
    {
        $componentes[self::COMPONENTE_BRAZO_TORSION] = [
            'nombre' => 'Brazo de Torsion',
            'cantidad' => 1,
            'dinamico' => true,
            'descripcion' => 'Un brazo por modulo, excepto el ultimo',
        ];

        return $componentes;
    }

    public static function getModulosPorLinea($lineaNombre)
    {
        return self::PASTEURIZADORES[$lineaNombre]['modulos'] ?? 0;
    }

    private static function normalizarCodigoComponente($componente): string
    {
        return strtoupper(trim((string) $componente));
    }

    public static function resolveComponentePorLinea($lineaNombre, $componente)
    {
        if (!$lineaNombre || !$componente) {
            return null;
        }

        $componentes = self::getComponentesPorLinea($lineaNombre);
        $componenteKey = self::normalizarCodigoComponente($componente);

        if (isset($componentes[$componenteKey])) {
            return [
                'key' => $componenteKey,
                'config' => $componentes[$componenteKey],
            ];
        }

        foreach ($componentes as $key => $config) {
            if (strtoupper($key) === $componenteKey) {
                return [
                    'key' => $key,
                    'config' => $config,
                ];
            }
        }

        return null;
    }

    public static function getTotalComponentesPorLineaYComponente($lineaNombre, $componente): int
    {
        $resolved = self::resolveComponentePorLinea($lineaNombre, $componente);
        return (int) ($resolved['config']['cantidad'] ?? 0);
    }

    public static function getNumerosComponentesPorModulo($lineaNombre, $componente, $modulo): array
    {
        return PasteurizadoraNumeracion::numeros($lineaNombre, (string) $componente, (int) $modulo);
    }

    public function numerosComponentesDelModulo(): array
    {
        return self::getNumerosComponentesPorModulo($this->linea?->nombre, $this->componente, $this->modulo);
    }

    /** Incluye la compatibilidad con registros antiguos que solo guardaban una cantidad. */
    public function componentesRevisadosEfectivos(): array
    {
        $componentes = self::normalizarComponentesRevisados($this->componentes_revisados);
        if ($componentes !== []) {
            return $componentes;
        }

        return array_slice($this->numerosComponentesDelModulo(), 0, max(0, (int) $this->cantidad_componentes_revisados));
    }

    public function getTotalComponentesPorComponente(): int
    {
        return self::getTotalComponentesPorLineaYComponente($this->linea?->nombre, $this->componente);
    }

    public static function normalizarComponentesRevisados($value, ?int $totalComponentes = null): array
    {
        $componentes = $value;

        if (is_string($componentes) && trim($componentes) !== '') {
            $decoded = json_decode($componentes, true);
            $componentes = is_array($decoded) ? $decoded : [];
        }

        if (!is_array($componentes)) {
            return [];
        }

        return collect($componentes)
            ->map(fn($item) => is_numeric($item) ? (int) $item : null)
            ->filter(fn($item) => $item !== null && $item > 0 && ($totalComponentes === null || $item <= $totalComponentes))
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    public static function buildResumenCicloComponenteFromCollection(
        $registros,
        int $totalComponentes,
        string $alcanceRevision = self::ALCANCE_REVISION_NIVEL_LADO
    ): array
    {
        $registros = self::ordenarRegistrosCronologicamente($registros);
        $ciclos = [];
        $registrosCiclo = collect();
        $estadoCiclo = self::inicializarEstadoCiclo($alcanceRevision);

        foreach ($registros as $registro) {
            $registrosCiclo->push($registro);
            $estadoCiclo = self::agregarRegistroAlEstadoCiclo($estadoCiclo, $registro, $totalComponentes, $alcanceRevision);

            if (self::estadoCicloCompleto($estadoCiclo, $totalComponentes, $alcanceRevision)) {
                $ciclos[] = [
                    'registros' => $registrosCiclo->values(),
                    'estado' => $estadoCiclo,
                    'completado' => true,
                ];

                $registrosCiclo = collect();
                $estadoCiclo = self::inicializarEstadoCiclo($alcanceRevision);
            }
        }

        if ($registrosCiclo->isNotEmpty()) {
            $ciclos[] = [
                'registros' => $registrosCiclo->values(),
                'estado' => $estadoCiclo,
                'completado' => self::estadoCicloCompleto($estadoCiclo, $totalComponentes, $alcanceRevision),
            ];
        }

        $cicloActivo = null;
        $ultimoCicloCompletado = null;

        foreach ($ciclos as $ciclo) {
            if ($ciclo['completado']) {
                $ultimoCicloCompletado = $ciclo;
                continue;
            }

            $cicloActivo = $ciclo;
        }

        $cicloVisible = $cicloActivo ?: $ultimoCicloCompletado;
        $estadoVisible = $cicloVisible['estado'] ?? self::inicializarEstadoCiclo($alcanceRevision);
        $resumenVisible = self::construirResumenEstadoCiclo($estadoVisible, $totalComponentes, $alcanceRevision);
        $estadoActual = $cicloActivo['estado'] ?? self::inicializarEstadoCiclo($alcanceRevision);
        $resumenActual = self::construirResumenEstadoCiclo($estadoActual, $totalComponentes, $alcanceRevision);

        return [
            'ciclos' => $ciclos,
            'ciclo_actual' => $cicloActivo,
            'ultimo_ciclo_completado' => $ultimoCicloCompletado,
            'registros_actuales' => collect($cicloActivo['registros'] ?? []),
            'registros_visibles' => collect($cicloVisible['registros'] ?? []),
            'estado_actual' => $estadoActual,
            'estado_visible' => $estadoVisible,
            'resumen_actual' => $resumenActual,
            'resumen_visible' => $resumenVisible,
            'tiene_ciclo_activo' => $cicloActivo !== null,
            'tiene_ciclo_completado' => $ultimoCicloCompletado !== null,
        ];
    }

    public static function getResumenCicloComponente($lineaId, $modulo, $componente, ?int $excludeId = null, ?string $area = null, ?string $tipoRegistro = null, ?PasteurizadoraRevisionContext $context = null): array
    {
        $linea = $context?->lineaFor($lineaId) ?? Linea::find($lineaId);
        $totalComponentes = self::getTotalComponentesPorLineaYComponente($linea?->nombre, $componente);
        $alcanceRevision = self::getAlcanceRevisionPorLineaYComponente($linea?->nombre, $componente);

        $query = self::queryForArea($area)
            ->where('linea_id', $lineaId)
            ->where('modulo', $modulo)
            ->where('componente', $componente)
            ->when($excludeId, fn ($query) => $query->where('id', '!=', $excludeId));

        $query = self::aplicarFiltroTipoRegistro($query, $tipoRegistro)
            ->orderBy('fecha_analisis')
            ->orderBy('created_at')
            ->orderBy('id');
        $registros = $context ? $context->records($query) : $query->get();

        return self::buildResumenCicloComponenteFromCollection($registros, $totalComponentes, $alcanceRevision);
    }

    public static function getComponentesRevisadosRegistrados($lineaId, $modulo, $componente, $lado = null, $nivel = null, ?int $excludeId = null, ?string $area = null, ?string $tipoRegistro = null, ?PasteurizadoraRevisionContext $context = null): array
    {
        $linea = $context?->lineaFor($lineaId) ?? Linea::find($lineaId);
        $totalComponentes = self::getTotalComponentesPorLineaYComponente($linea?->nombre, $componente);
        $alcanceRevision = self::getAlcanceRevisionPorLineaYComponente($linea?->nombre, $componente);

        return self::getResumenCicloComponente($lineaId, $modulo, $componente, $excludeId, $area, $tipoRegistro, $context)['registros_actuales']
            ->when($alcanceRevision === self::ALCANCE_REVISION_NIVEL_LADO && $lado, fn (Collection $registros) => $registros->where('lado', $lado))
            ->when($alcanceRevision !== self::ALCANCE_REVISION_MODULO && $nivel, fn (Collection $registros) => $registros->where('nivel', $nivel))
            ->flatMap(fn ($registro) => $registro->componentesRevisadosEfectivos())
            ->map(fn($item) => (int) $item)
            ->filter(fn($item) => $item > 0)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    public static function getComponentesPendientes($lineaId, $modulo, $componente, $lado = null, $nivel = null, ?int $excludeId = null, ?string $area = null, ?string $tipoRegistro = null, ?PasteurizadoraRevisionContext $context = null): array
    {
        $linea = $context?->lineaFor($lineaId) ?? Linea::find($lineaId);
        $totalComponentes = self::getTotalComponentesPorLineaYComponente($linea?->nombre, $componente);

        if ($totalComponentes <= 0) {
            return [];
        }

        return array_values(array_diff(
            self::getNumerosComponentesPorModulo($linea?->nombre, $componente, $modulo),
            self::getComponentesRevisadosRegistrados($lineaId, $modulo, $componente, $lado, $nivel, $excludeId, $area, $tipoRegistro, $context)
        ));
    }

    // ============================================================
    // MÃ‰TODOS PARA CONTEO POR LADO Y NIVEL
    // ============================================================

    public static function getCantidadComponentesRevisados($lineaId, $modulo, $componente, $lado = null, $nivel = null, ?int $excludeId = null, ?string $area = null, ?string $tipoRegistro = null, ?PasteurizadoraRevisionContext $context = null): int
    {
        return count(self::getComponentesRevisadosRegistrados($lineaId, $modulo, $componente, $lado, $nivel, $excludeId, $area, $tipoRegistro, $context));
    }

    public static function getCantidadComponentesPendientes($lineaId, $modulo, $componente, $lado = null, $nivel = null, ?int $excludeId = null, ?string $area = null, ?string $tipoRegistro = null, ?PasteurizadoraRevisionContext $context = null): int
    {
        $linea = $context?->lineaFor($lineaId) ?? Linea::find($lineaId);
        if (!$linea) {
            return 0;
        }

        $total = self::getTotalComponentesPorLineaYComponente($linea->nombre, $componente);
        $alreadyReviewed = self::getCantidadComponentesRevisados($lineaId, $modulo, $componente, $lado, $nivel, $excludeId, $area, $tipoRegistro, $context);

        return max(0, $total - $alreadyReviewed);
    }

    public static function getComponentesYaRevisados($lineaId, $modulo, $componente, $lado = null, $nivel = null, ?int $excludeId = null, ?string $area = null, ?string $tipoRegistro = null, ?PasteurizadoraRevisionContext $context = null): array
    {
        return self::getComponentesRevisadosRegistrados($lineaId, $modulo, $componente, $lado, $nivel, $excludeId, $area, $tipoRegistro, $context);
    }

    public static function getComponentesReinspeccionSeguimiento($lineaId, $modulo, $componente, $lado = null, $nivel = null, ?int $excludeId = null, ?string $area = null, ?PasteurizadoraRevisionContext $context = null): array
    {
        $linea = $context?->lineaFor($lineaId) ?? Linea::find($lineaId);
        $totalComponentes = self::getTotalComponentesPorLineaYComponente($linea?->nombre, $componente);
        $alcanceRevision = self::getAlcanceRevisionPorLineaYComponente($linea?->nombre, $componente);

        if ($totalComponentes <= 0) {
            return [];
        }

        $query = self::queryForArea($area)
            ->where('linea_id', $lineaId)
            ->where('modulo', $modulo)
            ->where('componente', $componente)
            ->when($alcanceRevision === self::ALCANCE_REVISION_NIVEL_LADO && $lado, fn ($query) => $query->where('lado', $lado))
            ->when($alcanceRevision !== self::ALCANCE_REVISION_MODULO && $nivel, fn ($query) => $query->where('nivel', $nivel))
            ->when($excludeId, fn ($query) => $query->where('id', '!=', $excludeId))
            ->orderBy('fecha_analisis')
            ->orderBy('created_at')
            ->orderBy('id');
        $registros = $context ? $context->records($query) : $query->get();

        $ultimoEstadoPorComponente = [];

        foreach ($registros as $registro) {
            $componentes = $registro->componentesRevisadosEfectivos();

            foreach ($componentes as $numeroComponente) {
                $ultimoEstadoPorComponente[(int) $numeroComponente] = $registro->estado;
            }
        }

        return collect($ultimoEstadoPorComponente)
            ->filter(fn ($estado) => self::esEstadoSeguimientoReinspeccion($estado))
            ->keys()
            ->map(fn ($numeroComponente) => (int) $numeroComponente)
            ->filter(fn ($numeroComponente) => in_array($numeroComponente, self::getNumerosComponentesPorModulo($linea?->nombre, $componente, $modulo), true))
            ->sort()
            ->values()
            ->all();
    }

    public static function getComponentesDisponiblesSeguimiento($lineaId, $modulo, $componente, $lado = null, $nivel = null, ?int $excludeId = null, ?string $area = null, ?PasteurizadoraRevisionContext $context = null): array
    {
        $pendientesQuick = self::getComponentesPendientes(
            $lineaId,
            $modulo,
            $componente,
            $lado,
            $nivel,
            $excludeId,
            $area,
            self::TIPO_REGISTRO_QUICK,
            $context
        );
        $reinspeccion = self::getComponentesReinspeccionSeguimiento($lineaId, $modulo, $componente, $lado, $nivel, $excludeId, $area, $context);

        return collect($pendientesQuick)
            ->merge($reinspeccion)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    public static function getComponentesBloqueadosSeguimiento($lineaId, $modulo, $componente, $lado = null, $nivel = null, ?int $excludeId = null, ?string $area = null, ?PasteurizadoraRevisionContext $context = null): array
    {
        $revisadosQuick = self::getComponentesYaRevisados(
            $lineaId,
            $modulo,
            $componente,
            $lado,
            $nivel,
            $excludeId,
            $area,
            self::TIPO_REGISTRO_QUICK,
            $context
        );
        $reinspeccion = self::getComponentesReinspeccionSeguimiento($lineaId, $modulo, $componente, $lado, $nivel, $excludeId, $area, $context);

        return collect($revisadosQuick)
            ->diff($reinspeccion)
            ->sort()
            ->values()
            ->all();
    }

    public static function getLadosPendientes($lineaId, $modulo, $componente, $nivel = null, ?string $area = null, ?string $tipoRegistro = null, ?PasteurizadoraRevisionContext $context = null)
    {
        $linea = $context?->lineaFor($lineaId) ?? Linea::find($lineaId);
        if (!self::requiereLado($linea?->nombre, $componente)) {
            return [];
        }

        $ladosPendientes = [];

        foreach (self::LADOS as $lado) {
            $remaining = self::getCantidadComponentesPendientes($lineaId, $modulo, $componente, $lado, $nivel, null, $area, $tipoRegistro, $context);
            if ($remaining > 0) {
                $ladosPendientes[] = $lado;
            }
        }

        return $ladosPendientes;
    }

    // ============================================================
    // MÃ‰TODOS PARA GESTIÃ“N DE LADOS Y NIVELES
    // ============================================================

    /**
     * Obtiene el siguiente lado a revisar para un nivel específico
     * @return string|null El siguiente lado (VAPOR o PASILLO) o null si ambos están completos
     */
    public static function getSiguienteLado($lineaId, $modulo, $componente, $ladoActual = null, $nivel = null, ?string $area = null, ?string $tipoRegistro = null, ?PasteurizadoraRevisionContext $context = null)
    {
        $linea = $context?->lineaFor($lineaId) ?? Linea::find($lineaId);
        if (!self::requiereLado($linea?->nombre, $componente)) {
            return null;
        }

        $ladosPendientes = self::getLadosPendientes($lineaId, $modulo, $componente, $nivel, $area, $tipoRegistro, $context);

        if (empty($ladosPendientes)) {
            return null; // Ambos lados están completos para este nivel
        }

        if (!$ladoActual) {
            return reset($ladosPendientes); // Retorna el primer lado pendiente
        }

        // Si el lado actual es VAPOR, intenta PASILLO
        if ($ladoActual === 'VAPOR') {
            return in_array('PASILLO', $ladosPendientes) ? 'PASILLO' : null;
        }

        // Si el lado actual es PASILLO, intenta VAPOR
        if ($ladoActual === 'PASILLO') {
            return in_array('VAPOR', $ladosPendientes) ? 'VAPOR' : null;
        }

        return null;
    }

    public static function getSiguienteRevisionContexto($lineaId, $modulo, $componente, $nivelActual = null, $ladoActual = null, ?string $area = null, ?string $tipoRegistro = null, ?PasteurizadoraRevisionContext $context = null)
    {
        $linea = $context?->lineaFor($lineaId) ?? Linea::find($lineaId);
        $alcanceRevision = self::getAlcanceRevisionPorLineaYComponente($linea?->nombre, $componente);

        if ($alcanceRevision === self::ALCANCE_REVISION_MODULO) {
            $remaining = self::getCantidadComponentesPendientes($lineaId, $modulo, $componente, null, null, null, $area, $tipoRegistro, $context);

            return $remaining > 0 ? [
                'nivel' => null,
                'lado' => null,
            ] : null;
        }

        if ($alcanceRevision === self::ALCANCE_REVISION_NIVEL) {
            $niveles = self::NIVELES;

            if ($nivelActual && in_array($nivelActual, $niveles, true)) {
                $remaining = self::getCantidadComponentesPendientes($lineaId, $modulo, $componente, null, $nivelActual, null, $area, $tipoRegistro, $context);

                if ($remaining > 0) {
                    return [
                        'nivel' => $nivelActual,
                        'lado' => null,
                    ];
                }

                $indiceActual = array_search($nivelActual, $niveles, true);
                if ($indiceActual !== false) {
                    $niveles = array_slice($niveles, $indiceActual + 1);
                }
            }

            foreach ($niveles as $nivel) {
                $remaining = self::getCantidadComponentesPendientes($lineaId, $modulo, $componente, null, $nivel, null, $area, $tipoRegistro, $context);

                if ($remaining > 0) {
                    return [
                        'nivel' => $nivel,
                        'lado' => null,
                    ];
                }
            }

            return null;
        }

        $niveles = self::NIVELES;

        if ($nivelActual && in_array($nivelActual, $niveles, true)) {
            $siguienteLado = self::getSiguienteLado($lineaId, $modulo, $componente, $ladoActual, $nivelActual, $area, $tipoRegistro, $context);

            if ($siguienteLado) {
                return [
                    'nivel' => $nivelActual,
                    'lado' => $siguienteLado,
                ];
            }

            $indiceActual = array_search($nivelActual, $niveles, true);
            if ($indiceActual !== false) {
                $niveles = array_slice($niveles, $indiceActual + 1);
            }
        }

        foreach ($niveles as $nivel) {
            $ladosPendientes = self::getLadosPendientes($lineaId, $modulo, $componente, $nivel, $area, $tipoRegistro, $context);

            if (!empty($ladosPendientes)) {
                return [
                    'nivel' => $nivel,
                    'lado' => reset($ladosPendientes),
                ];
            }
        }

        return null;
    }

    /**
     * Obtiene el siguiente nivel a revisar
     * @return string|null El siguiente nivel (SUPERIOR o INFERIOR) o null si ambos están completos
     */
    public static function getSiguienteNivel($lineaId, $modulo, $componente, $nivelActual = null, ?string $area = null, ?string $tipoRegistro = null, ?PasteurizadoraRevisionContext $context = null)
    {
        $siguiente = self::getSiguienteRevisionContexto($lineaId, $modulo, $componente, $nivelActual, null, $area, $tipoRegistro, $context);

        if (!$siguiente) {
            return null;
        }

        return $siguiente['nivel'] !== $nivelActual ? $siguiente['nivel'] : null;
    }

    /**
     * Verifica si un nivel está completamente revisado
     */
    public static function nivelCompletado($lineaId, $modulo, $componente, $nivel, ?string $area = null, ?string $tipoRegistro = null, ?PasteurizadoraRevisionContext $context = null)
    {
        $linea = $context?->lineaFor($lineaId) ?? Linea::find($lineaId);
        $alcanceRevision = self::getAlcanceRevisionPorLineaYComponente($linea?->nombre, $componente);

        if ($alcanceRevision === self::ALCANCE_REVISION_MODULO) {
            return self::getCantidadComponentesPendientes($lineaId, $modulo, $componente, null, null, null, $area, $tipoRegistro, $context) === 0;
        }

        if ($alcanceRevision === self::ALCANCE_REVISION_NIVEL) {
            return self::getCantidadComponentesPendientes($lineaId, $modulo, $componente, null, $nivel, null, $area, $tipoRegistro, $context) === 0;
        }

        $ladosPendientes = self::getLadosPendientes($lineaId, $modulo, $componente, $nivel, $area, $tipoRegistro, $context);
        return empty($ladosPendientes);
    }

    /**
     * Obtiene información del estado de revisión de lados y niveles
     */
    public static function getEstadoRevision($lineaId, $modulo, $componente, $nivel = null, ?string $area = null, ?string $tipoRegistro = null, ?PasteurizadoraRevisionContext $context = null)
    {
        $niveles = self::NIVELES;
        $estado = [];
        $linea = $context?->lineaFor($lineaId) ?? Linea::find($lineaId);
        $alcanceRevision = self::getAlcanceRevisionPorLineaYComponente($linea?->nombre, $componente);

        if ($alcanceRevision === self::ALCANCE_REVISION_MODULO) {
            $completado = self::getCantidadComponentesPendientes($lineaId, $modulo, $componente, null, null, null, $area, $tipoRegistro, $context) === 0;

            foreach ($niveles as $niv) {
                $estado[$niv] = [
                    'completado' => $completado,
                    'lados_pendientes' => [],
                ];
            }

            return $estado;
        }

        if ($alcanceRevision === self::ALCANCE_REVISION_NIVEL) {
            foreach ($niveles as $niv) {
                $estado[$niv] = [
                    'completado' => self::nivelCompletado($lineaId, $modulo, $componente, $niv, $area, $tipoRegistro, $context),
                    'lados_pendientes' => [],
                ];
            }

            return $estado;
        }

        foreach ($niveles as $niv) {
            $estado[$niv] = [
                'completado' => self::nivelCompletado($lineaId, $modulo, $componente, $niv, $area, $tipoRegistro, $context),
                'lados_pendientes' => self::getLadosPendientes($lineaId, $modulo, $componente, $niv, $area, $tipoRegistro, $context)
            ];
        }

        return $estado;
    }

    /**
     * Obtiene los números de componentes revisados agrupados por clave
     * (linea|componente|modulo|nivel|lado).
     */
    public static function getComponentesRevisadosDetalladosParaHistorico($lineaIds, ?string $area = null): array
    {
        if (empty($lineaIds)) {
            return [];
        }

        $lineasPorId = Linea::whereIn('id', $lineaIds)
            ->pluck('nombre', 'id')
            ->all();

        $registros = self::queryForArea($area)
            ->select([
                'linea_id',
                'componente',
                'modulo',
                'nivel',
                'lado',
                'componentes_revisados',
                'cantidad_componentes_revisados',
                'total_componentes',
            ])
            ->whereIn('linea_id', $lineaIds)
            ->orderBy('created_at', 'desc')
            ->get();

        $agrupado = $registros->groupBy(function ($registro) use ($lineasPorId) {
            $lineaNombre = $lineasPorId[$registro->linea_id] ?? null;
            $alcanceRevision = self::getAlcanceRevisionPorLineaYComponente($lineaNombre, $registro->componente);

            return implode('|', [
                $registro->linea_id,
                strtoupper((string) $registro->componente),
                (int) $registro->modulo,
                $alcanceRevision === self::ALCANCE_REVISION_MODULO ? '' : strtoupper(trim((string) $registro->nivel)),
                $alcanceRevision === self::ALCANCE_REVISION_NIVEL_LADO ? strtoupper(trim((string) $registro->lado)) : '',
            ]);
        });

        $resultado = [];
        foreach ($agrupado as $clave => $items) {
            $componentesUnicos = collect();
            foreach ($items as $item) {
                $lineaNombre = $lineasPorId[$item->linea_id] ?? null;
                $componentes = self::normalizarComponentesRevisados($item->componentes_revisados);

                // Compatibilidad con registros antiguos que solo guardaban la cantidad.
                if ($componentes === []) {
                    $componentes = array_slice(
                        self::getNumerosComponentesPorModulo($lineaNombre, $item->componente, (int) $item->modulo),
                        0,
                        max(0, (int) $item->cantidad_componentes_revisados)
                    );
                }

                $componentesUnicos = $componentesUnicos->merge($componentes);
            }
            $resultado[$clave] = $componentesUnicos
                ->map(fn ($componente) => (int) $componente)
                ->filter(fn ($componente) => $componente > 0)
                ->unique()
                ->sort()
                ->values()
                ->all();
        }

        return $resultado;
    }

    /**
     * Conserva la API de conteo usada por otros consumidores del histórico.
     */
    public static function getComponentesRevisadosAgrupadosParaHistorico($lineaIds, ?string $area = null): array
    {
        return collect(self::getComponentesRevisadosDetalladosParaHistorico($lineaIds, $area))
            ->map(fn (array $componentes) => count($componentes))
            ->all();
    }

    /**
     * Obtiene el último registro de análisis para una combinación específica
     * Útil para mostrar información actualizada en el histórico
     */
    public static function getUltimoRegistro($lineaId, $modulo, $componente, $nivel, $lado, ?string $area = null)
    {
        return self::queryForArea($area)
            ->where('linea_id', $lineaId)
            ->where('modulo', $modulo)
            ->where('componente', $componente)
            ->where('nivel', $nivel)
            ->where('lado', $lado)
            ->where('resuelto_por_cambio', false)
            ->latest('fecha_analisis')
            ->latest('created_at')
            ->first();
    }

    /**
     * Obtiene el ultimo indicador pendiente por componente numerado y ubicacion fisica.
     *
     * Un registro en Buen estado solo resuelve la misma clave de componente,
     * nivel, lado y alcance que registro la anomalia. El resto del historial se
     * conserva y los estados no anomalos distintos de Buen estado no ocultan un
     * indicador que aun no ha sido resuelto.
     */
    public static function getIndicadoresActivos($registros, ?string $lineaNombre = null, ?string $componente = null): array
    {
        $registros = self::ordenarRegistrosCronologicamente($registros);

        if ($registros->isEmpty()) {
            return [];
        }

        $lineaNombre ??= $registros->first()->linea?->nombre;
        $componente ??= $registros->first()->componente;
        $alcanceRevision = self::getAlcanceRevisionPorLineaYComponente($lineaNombre, $componente);
        $activos = [];

        foreach ($registros as $registro) {
            $estado = self::normalizarEstado($registro->estado);
            $componentes = self::normalizarComponentesRevisados($registro->componentes_revisados);

            if ($componentes === [] && $lineaNombre) {
                $componentes = array_slice(
                    self::getNumerosComponentesPorModulo($lineaNombre, $componente, (int) $registro->modulo),
                    0,
                    max(0, (int) $registro->cantidad_componentes_revisados)
                );
            }

            foreach ($componentes as $numeroComponente) {
                $numeroComponente = (int) $numeroComponente;
                if ($numeroComponente <= 0) {
                    continue;
                }

                $clave = self::claveIndicadorActivo($numeroComponente, $registro, $alcanceRevision);

                if (self::esEstadoBueno($estado)) {
                    unset($activos[$clave]);
                    continue;
                }

                if (!self::esEstadoSeguimientoReinspeccion($estado)) {
                    continue;
                }

                $activos[$clave] = [
                    'clave' => $clave,
                    'numero_componente' => $numeroComponente,
                    'estado' => $estado,
                    'nivel' => $registro->nivel,
                    'lado' => $registro->lado,
                    'registro_id' => $registro->id,
                    'registro' => $registro,
                ];
            }
        }

        return collect($activos)
            ->sortByDesc(function (array $indicador) {
                $registro = $indicador['registro'];

                return implode('-', [
                    $registro->fecha_analisis?->format('Ymd') ?? '00000000',
                    str_pad((string) ($registro->created_at?->timestamp ?? 0), 12, '0', STR_PAD_LEFT),
                    str_pad((string) ($registro->id ?? 0), 10, '0', STR_PAD_LEFT),
                ]);
            })
            ->values()
            ->all();
    }

    private static function claveIndicadorActivo(int $numeroComponente, $registro, string $alcanceRevision): string
    {
        $nivel = strtoupper(trim((string) ($registro->nivel ?? '')));
        $lado = strtoupper(trim((string) ($registro->lado ?? '')));

        $ubicacion = match ($alcanceRevision) {
            self::ALCANCE_REVISION_MODULO => 'MODULO',
            self::ALCANCE_REVISION_NIVEL => 'NIVEL:' . ($nivel !== '' ? $nivel : 'SIN_NIVEL'),
            default => implode('|', [
                'NIVEL:' . ($nivel !== '' ? $nivel : 'SIN_NIVEL'),
                'LADO:' . ($lado !== '' ? $lado : 'SIN_LADO'),
            ]),
        };

        return 'COMPONENTE:' . $numeroComponente . '|' . $ubicacion;
    }

    // ============================================================
    // RELACIONES
    // ============================================================

    public function linea()
    {
        return $this->belongsTo(Linea::class);
    }

    public function usuario()
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }

    public function registroResolutor()
    {
        return $this->belongsTo(self::class, 'id_registro_que_resolvio');
    }

    public function registrosResueltos()
    {
        return $this->hasMany(self::class, 'id_registro_que_resolvio');
    }

    // ============================================================
    // SCOPES
    // ============================================================

    public function scopePorLinea($query, $lineaId)
    {
        return $query->where('linea_id', $lineaId);
    }

    public function scopePorModulo($query, $modulo)
    {
        return $query->where('modulo', $modulo);
    }

    public function scopePorComponente($query, $componente)
    {
        return $query->where('componente', $componente);
    }

    public function scopePorLado($query, $lado)
    {
        return $query->where('lado', $lado);
    }

    public function scopePorNivel($query, $nivel)
    {
        return $query->where('nivel', $nivel);
    }

    public function scopeEntreFechas($query, $inicio, $fin)
    {
        return $query->whereBetween('fecha_analisis', [$inicio, $fin]);
    }

    public function scopeTipoRegistro($query, ?string $tipoRegistro)
    {
        return $query->where('tipo_registro', self::normalizarTipoRegistro($tipoRegistro));
    }

    public function scopeQuick($query)
    {
        return $query->where(function ($subQuery) {
            $subQuery->where('tipo_registro', self::TIPO_REGISTRO_QUICK)
                ->orWhereNull('tipo_registro');
        });
    }

    public function scopeNormal($query)
    {
        return $query->where('tipo_registro', self::TIPO_REGISTRO_NORMAL);
    }

    public function scopeActivos($query)
    {
        return $query->where('resuelto_por_cambio', false);
    }

    public function scopeResueltos($query)
    {
        return $query->where('resuelto_por_cambio', true);
    }

    public function scopeRequiereAtencion($query)
    {
        return $query->whereIn('estado', self::estadosDanado())->where('resuelto_por_cambio', false);
    }

    // ============================================================
    // ACCESSORS
    // ============================================================

    public function getComponenteNombreAttribute()
    {
        $lineaNombre = $this->linea ? $this->linea->nombre : null;
        $componentes = self::getComponentesPorLinea($lineaNombre);
        return $componentes[$this->componente]['nombre'] ?? $this->componente;
    }

    public function getModuloNombreAttribute()
    {
        return "Módulo {$this->modulo}";
    }

    public function getFechaFormateadaAttribute()
    {
        return $this->fecha_analisis ? $this->fecha_analisis->format('d/m/Y') : 'Sin fecha';
    }

    public function getHoraFormateadaAttribute()
    {
        return $this->created_at ? $this->created_at->format('H:i') : '';
    }

    public function getTieneImagenesAttribute()
    {
        return !empty($this->evidencia_fotos);
    }

    public function getCantidadImagenesAttribute()
    {
        return $this->evidencia_fotos ? count($this->evidencia_fotos) : 0;
    }

    public function getFechaResolucionFormateadaAttribute()
    {
        return $this->fecha_resolucion ? $this->fecha_resolucion->format('d/m/Y H:i') : null;
    }

    public function getEsCambioAttribute()
    {
        return self::esEstadoCambiado($this->estado);
    }

    public function getEsDanioAttribute()
    {
        return self::esEstadoDanado($this->estado);
    }

    public function getLadoIconoAttribute()
    {
        return $this->lado === 'VAPOR' ? 'fa-wind' : 'fa-walking';
    }

    public function getLadoColorAttribute()
    {
        return $this->lado === 'VAPOR' ? 'red' : 'blue';
    }

    public function getLadoClaseAttribute()
    {
        return $this->lado === 'VAPOR' ? 'bg-red-100 text-red-800' : 'bg-blue-100 text-blue-800';
    }

    public function getEstadoBadgeAttribute()
    {
        if ($this->es_danio) {
            return ['class' => 'bg-red-100 text-red-800', 'icon' => 'fa-times-circle'];
        }

        return match ($this->estado) {
            self::ESTADO_BUENO => ['class' => 'bg-green-100 text-green-800', 'icon' => 'fa-check-circle'],
            self::ESTADO_REQUIERE_REVISION => ['class' => 'bg-yellow-100 text-yellow-800', 'icon' => 'fa-tools'],
            'Desgaste moderado', 'Desgaste severo' => ['class' => 'bg-orange-100 text-orange-800', 'icon' => 'fa-exclamation-triangle'],
            self::ESTADO_CAMBIADO => ['class' => 'bg-blue-100 text-blue-800', 'icon' => 'fa-exchange-alt'],
            default => ['class' => 'bg-gray-100 text-gray-800', 'icon' => 'fa-question-circle'],
        };
    }

    public function getEstadoAttribute($value)
    {
        return self::normalizarEstado($value);
    }

    public function getTipoRegistroAttribute($value): string
    {
        return self::normalizarTipoRegistro($value);
    }

    public function getEsRegistroQuickAttribute(): bool
    {
        return $this->tipo_registro === self::TIPO_REGISTRO_QUICK;
    }

    public function getEsRegistroNormalAttribute(): bool
    {
        return $this->tipo_registro === self::TIPO_REGISTRO_NORMAL;
    }

    public function getTipoRegistroLabelAttribute(): string
    {
        return $this->es_registro_normal
            ? 'Revisión programada'
            : 'Revisión de seguimiento';
    }

    public function getComponentesRevisadosListaAttribute(): array
    {
        return $this->componentesRevisadosEfectivos();
    }

    public function getNumeroComponentePrincipalAttribute(): ?int
    {
        return $this->componentes_revisados_lista[0] ?? null;
    }

    public function getPorcentajeAvanceAttribute()
    {
        $total = $this->total_componentes ?? 0;
        $revisadas = count($this->componentesRevisadosEfectivos());

        if ($revisadas === 0) {
            $revisadas = $this->cantidad_componentes_revisados ?? 0;
        }

        if ($total > 0) {
            return round(($revisadas / $total) * 100, 1);
        }
        return 0;
    }

    // ============================================================
    // MÃ‰TODOS DE UTILIDAD
    // ============================================================

    public function isAnalisisCompleto()
    {
        $total = $this->total_componentes ?? 0;
        $revisadas = $this->cantidad_componentes_revisados ?? 0;
        return $revisadas >= $total;
    }

    public function marcarComoResuelto($registroResolutor, $nota = null)
    {
        $numeroOrden = $registroResolutor->numero_orden ?: 'sin numero de orden';

        $this->update([
            'resuelto_por_cambio' => true,
            'fecha_resolucion' => now(),
            'id_registro_que_resolvio' => $registroResolutor->id,
            'nota_resolucion' => $nota ?: "Resuelto por orden #{$numeroOrden}"
        ]);
    }

    public function getDaniosPendientes()
    {
        return self::queryForArea($this->area)
            ->where('linea_id', $this->linea_id)
            ->where('modulo', $this->modulo)
            ->where('componente', $this->componente)
            ->whereIn('estado', self::estadosDanado())
            ->where('resuelto_por_cambio', false)
            ->where('id', '!=', $this->id)
            ->get();
    }

    public function getHistorialCompleto()
    {
        return self::queryForArea($this->area)
            ->where('linea_id', $this->linea_id)
            ->where('modulo', $this->modulo)
            ->where('componente', $this->componente)
            ->orderBy('fecha_analisis', 'desc')
            ->get();
    }

    // ============================================================
    // ANÃLISIS 52-12-4
    // ============================================================

    public function getAnalisis52124()
    {
        return [
            '52_semanas' => [
                'anterior' => $this->valor_anterior_52,
                'actual' => $this->valor_actual_52,
                'variacion' => $this->calcularVariacion($this->valor_anterior_52, $this->valor_actual_52)
            ],
            '12_semanas' => [
                'anterior' => $this->valor_anterior_12,
                'actual' => $this->valor_actual_12,
                'variacion' => $this->calcularVariacion($this->valor_anterior_12, $this->valor_actual_12)
            ],
            '4_semanas' => [
                'anterior' => $this->valor_anterior_4,
                'actual' => $this->valor_actual_4,
                'variacion' => $this->calcularVariacion($this->valor_anterior_4, $this->valor_actual_4)
            ],
        ];
    }

    private function calcularVariacion($anterior, $actual)
    {
        if ($anterior === null || $actual === null) return null;
        if ($anterior == 0) return 100;
        return round((($actual - $anterior) / $anterior) * 100, 1);
    }

    // ============================================================
    // EVENTOS
    // ============================================================

    protected static function booted()
    {
        static::addGlobalScope(self::DEFAULT_AREA_GLOBAL_SCOPE, function ($builder) {
            $builder->where(function ($query) {
                $query->where('area', self::AREA_MECANICA)
                    ->orWhereNull('area');
            });
        });

        static::creating(function ($analisis) {
            $analisis->area = self::normalizarArea($analisis->area ?? self::AREA_MECANICA);
        });

        static::created(function ($analisis) {
            \Log::info("Nuevo análisis creado ID: {$analisis->id}");
            event(new \App\Events\AnalisisPasteurizadoraCreado($analisis));
        });

        static::updated(function ($analisis) {
            \Log::info("Análisis actualizado ID: {$analisis->id}");
            event(new \App\Events\AnalisisPasteurizadoraCreado($analisis));
        });
    }

    public function setComponentesRevisadosAttribute($value)
    {
        $componentes = self::normalizarComponentesRevisados($value);

        $this->attributes['componentes_revisados'] = json_encode($componentes);
        $this->attributes['cantidad_componentes_revisados'] = count($componentes);
    }

    public function setEstadoAttribute($value)
    {
        $this->attributes['estado'] = self::normalizarEstado($value);
    }

    private static function ordenarRegistrosCronologicamente($registros): Collection
    {
        return collect($registros)
            ->sortBy(function ($registro) {
                $fechaAnalisis = $registro->fecha_analisis?->format('Ymd') ?? '00000000';
                $createdAt = str_pad((string) ($registro->created_at?->timestamp ?? 0), 12, '0', STR_PAD_LEFT);
                $id = str_pad((string) ($registro->id ?? 0), 10, '0', STR_PAD_LEFT);

                return $fechaAnalisis . '-' . $createdAt . '-' . $id;
            })
            ->values();
    }

    private static function aplicarFiltroTipoRegistro($query, ?string $tipoRegistro)
    {
        if ($tipoRegistro === null) {
            return $query;
        }

        return self::normalizarTipoRegistro($tipoRegistro) === self::TIPO_REGISTRO_NORMAL
            ? $query->normal()
            : $query->quick();
    }

    private static function inicializarEstadoCiclo(string $alcanceRevision = self::ALCANCE_REVISION_NIVEL_LADO): array
    {
        if ($alcanceRevision === self::ALCANCE_REVISION_MODULO) {
            return ['componentes' => []];
        }

        if ($alcanceRevision === self::ALCANCE_REVISION_NIVEL) {
            return collect(self::NIVELES)
                ->mapWithKeys(fn (string $nivel) => [$nivel => []])
                ->all();
        }

        $estado = [];

        foreach (self::NIVELES as $nivel) {
            foreach (self::LADOS as $lado) {
                $estado[$nivel][$lado] = [];
            }
        }

        return $estado;
    }

    private static function agregarRegistroAlEstadoCiclo(
        array $estado,
        $registro,
        int $totalComponentes,
        string $alcanceRevision = self::ALCANCE_REVISION_NIVEL_LADO
    ): array
    {
        $componentes = $registro->componentesRevisadosEfectivos();

        if ($alcanceRevision === self::ALCANCE_REVISION_MODULO) {
            $estado['componentes'] = collect(array_merge($estado['componentes'] ?? [], $componentes))
                ->map(fn ($item) => (int) $item)
                ->filter(fn ($item) => $item > 0)
                ->unique()
                ->sort()
                ->values()
                ->all();

            return $estado;
        }

        if ($alcanceRevision === self::ALCANCE_REVISION_NIVEL) {
            $nivel = $registro->nivel;

            if (!isset($estado[$nivel])) {
                return $estado;
            }

            $estado[$nivel] = collect(array_merge($estado[$nivel], $componentes))
                ->map(fn ($item) => (int) $item)
                ->filter(fn ($item) => $item > 0)
                ->unique()
                ->sort()
                ->values()
                ->all();

            return $estado;
        }

        $nivel = $registro->nivel;
        $lado = $registro->lado;

        if (!isset($estado[$nivel][$lado])) {
            return $estado;
        }

        $estado[$nivel][$lado] = collect(array_merge($estado[$nivel][$lado], $componentes))
            ->map(fn ($item) => (int) $item)
            ->filter(fn ($item) => $item > 0)
            ->unique()
            ->sort()
            ->values()
            ->all();

        return $estado;
    }

    private static function estadoCicloCompleto(
        array $estado,
        int $totalComponentes,
        string $alcanceRevision = self::ALCANCE_REVISION_NIVEL_LADO
    ): bool
    {
        if ($totalComponentes <= 0) {
            return false;
        }

        if ($alcanceRevision === self::ALCANCE_REVISION_MODULO) {
            return count($estado['componentes'] ?? []) >= $totalComponentes;
        }

        if ($alcanceRevision === self::ALCANCE_REVISION_NIVEL) {
            foreach (self::NIVELES as $nivel) {
                if (count($estado[$nivel] ?? []) < $totalComponentes) {
                    return false;
                }
            }

            return true;
        }

        foreach (self::NIVELES as $nivel) {
            foreach (self::LADOS as $lado) {
                if (count($estado[$nivel][$lado] ?? []) < $totalComponentes) {
                    return false;
                }
            }
        }

        return true;
    }

    private static function construirResumenEstadoCiclo(
        array $estado,
        int $totalComponentes,
        string $alcanceRevision = self::ALCANCE_REVISION_NIVEL_LADO
    ): array
    {
        if ($alcanceRevision === self::ALCANCE_REVISION_MODULO) {
            $completado = $totalComponentes > 0 && count($estado['componentes'] ?? []) >= $totalComponentes;
            $estadoPorNivel = collect(self::NIVELES)
                ->mapWithKeys(fn (string $nivel) => [
                    $nivel => [
                        'completado' => $completado,
                        'lados_pendientes' => [],
                    ],
                ])
                ->all();

            return [
                'completado' => $completado,
                'estado_por_nivel' => $estadoPorNivel,
                'siguiente_revision' => $completado ? null : [
                    'nivel' => null,
                    'lado' => null,
                ],
            ];
        }

        if ($alcanceRevision === self::ALCANCE_REVISION_NIVEL) {
            $estadoPorNivel = [];
            $siguienteRevision = null;
            $completado = $totalComponentes > 0;

            foreach (self::NIVELES as $nivel) {
                $revisados = count($estado[$nivel] ?? []);
                $nivelCompletado = $revisados >= $totalComponentes;

                if (!$nivelCompletado) {
                    $completado = false;
                }

                $estadoPorNivel[$nivel] = [
                    'completado' => $nivelCompletado,
                    'lados_pendientes' => [],
                ];

                if (!$siguienteRevision && !$nivelCompletado) {
                    $siguienteRevision = [
                        'nivel' => $nivel,
                        'lado' => null,
                    ];
                }
            }

            return [
                'completado' => $completado,
                'estado_por_nivel' => $estadoPorNivel,
                'siguiente_revision' => $siguienteRevision,
            ];
        }

        $estadoPorNivel = [];
        $siguienteRevision = null;
        $completado = $totalComponentes > 0;

        foreach (self::NIVELES as $nivel) {
            $ladosPendientes = [];

            foreach (self::LADOS as $lado) {
                $revisados = count($estado[$nivel][$lado] ?? []);

                if ($revisados < $totalComponentes) {
                    $ladosPendientes[] = $lado;
                    $completado = false;
                }
            }

            $estadoPorNivel[$nivel] = [
                'completado' => empty($ladosPendientes),
                'lados_pendientes' => $ladosPendientes,
            ];

            if (!$siguienteRevision && !empty($ladosPendientes)) {
                $siguienteRevision = [
                    'nivel' => $nivel,
                    'lado' => $ladosPendientes[0],
                ];
            }
        }

        return [
            'completado' => $completado,
            'estado_por_nivel' => $estadoPorNivel,
            'siguiente_revision' => $siguienteRevision,
        ];
    }
}
