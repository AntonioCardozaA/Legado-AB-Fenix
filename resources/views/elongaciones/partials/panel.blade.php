@php
    use App\Models\Elongacion;

    $lineasPanel = request()->filled('linea')
        ? collect([(string) request('linea')])
        : collect($lineas)->merge($registrosPorLinea->keys())->unique()->sort()->values();
    $filtrosHistorial = request()->only(['estado', 'proveedor', 'cadena_ciclo_id', 'fecha_desde', 'fecha_hasta']);
    $ultimos = $registrosPorLinea->map(fn ($registros) => $registros->first());
    $totalConDatos = $ultimos->count();
    $estados = $ultimos->countBy('estado_general');
    $promedio = $ultimos->avg(fn ($registro) => max($registro->bombas_porcentaje, $registro->vapor_porcentaje));
    $ultimaMedicion = $ultimos->max('created_at');
    $indicadores = [
        ['tone' => 'blue', 'icon' => 'fa-industry', 'label' => 'Lavadoras en monitoreo', 'value' => $totalConDatos],
        ['tone' => 'normal', 'icon' => 'fa-circle-check', 'label' => 'En buen estado', 'value' => $estados->get('normal', 0)],
        ['tone' => 'alerta', 'icon' => 'fa-triangle-exclamation', 'label' => 'En revisión', 'value' => $estados->get('alerta', 0)],
        ['tone' => 'critico', 'icon' => 'fa-circle-exclamation', 'label' => 'Requieren cambio', 'value' => $estados->get('critico', 0)],
        ['tone' => 'blue', 'icon' => 'fa-chart-simple', 'label' => 'Promedio general', 'value' => $promedio === null ? '—' : number_format($promedio, 2) . '%'],
    ];
    $estadosTarjeta = [
        'normal' => ['label' => 'Buen estado', 'detail' => 'Dentro de límites', 'icon' => 'fa-circle-check'],
        'alerta' => ['label' => 'En revisión', 'detail' => 'Rango de compra', 'icon' => 'fa-triangle-exclamation'],
        'critico' => ['label' => 'Crítico', 'detail' => 'Requiere cambio', 'icon' => 'fa-circle-exclamation'],
        'sin-datos' => ['label' => 'Sin datos', 'detail' => 'Sin lectura', 'icon' => 'fa-circle-minus'],
    ];
    $compra = number_format(Elongacion::LIMITE_COMPRAR, 2);
    $cambio = number_format(Elongacion::LIMITE_CAMBIO, 2);
    $marcaCompra = Elongacion::LIMITE_COMPRAR * 100 / Elongacion::LIMITE_CAMBIO;
    $limites = [
        ['tone' => 'normal', 'label' => 'Normal', 'value' => '< ' . $compra . '%'],
        ['tone' => 'alerta', 'label' => 'Compra', 'value' => '≥ ' . $compra . '% y < ' . $cambio . '%'],
        ['tone' => 'critico', 'label' => 'Cambio', 'value' => '≥ ' . $cambio . '%'],
    ];
    $series = $registrosPorLinea->sortKeys()->map(fn ($registros, $linea) => [
        'label' => $linea,
        'data' => $registros->whereNotNull('created_at')->reverse()->values()->map(fn ($registro) => [
            'x' => $registro->created_at->getTimestampMs(),
            'y' => (float) max($registro->bombas_porcentaje, $registro->vapor_porcentaje),
        ]),
    ])->filter(fn ($serie) => $serie['data']->isNotEmpty())->values();
@endphp

<section class="elongaciones-kpis" aria-label="Resumen de elongaciones">
    @foreach ($indicadores as $indicador)
        <article class="elongaciones-panel elongaciones-kpi" data-tone="{{ $indicador['tone'] }}">
            <i class="fas {{ $indicador['icon'] }} elongaciones-kpi-icon" aria-hidden="true"></i>
            <div>
                <strong>{{ $indicador['value'] }}</strong>
                <div>{{ $indicador['label'] }}</div>
                @if ($indicador['tone'] !== 'blue' && $totalConDatos)
                    <small>{{ number_format($indicador['value'] * 100 / $totalConDatos, 1) }}%</small>
                @endif
            </div>
        </article>
    @endforeach
</section>

<section class="elongaciones-machines" aria-label="Estado por lavadora" style="--purchase-threshold: {{ $marcaCompra }}%">
    @foreach ($lineasPanel as $linea)
        @php
            $registro = $ultimos->get($linea);
            $estado = $registro?->estado_general ?? 'sin-datos';
            $etiqueta = $estadosTarjeta[$estado];
            $maximo = $registro ? max($registro->bombas_porcentaje, $registro->vapor_porcentaje) : null;
            $progreso = $registro ? min(100, max(0, $maximo * 100 / Elongacion::LIMITE_CAMBIO)) : 0;
            $urlHistorial = route('elongaciones.index', ['linea' => $linea, 'historial' => 1] + $filtrosHistorial);
        @endphp
        <article class="elongaciones-panel elongaciones-machine" data-tone="{{ $estado }}" style="--progress: {{ $progreso }}%">
            <a class="elongaciones-machine-summary"
               href="{{ $urlHistorial }}"
               data-history-line="{{ $linea }}"
               aria-label="Historial de mediciones de {{ $linea }}"
               aria-describedby="@if ($registro) elongaciones-lados-{{ $loop->iteration }} @endif elongaciones-datos-{{ $loop->iteration }} elongaciones-fecha-{{ $loop->iteration }}"
               aria-haspopup="dialog"
               aria-controls="elongaciones-history-dialog">
                <span class="elongaciones-machine-heading">
                    <strong class="elongaciones-machine-name">{{ $linea }}</strong>
                    <span class="elongaciones-status">
                        <i class="fas {{ $etiqueta['icon'] }}" aria-hidden="true"></i>
                        {{ $etiqueta['label'] }}
                    </span>
                    <span class="elongaciones-machine-chevron" aria-hidden="true"></span>
                </span>

                <span class="elongaciones-machine-main">
                    <img src="{{ asset('images/icono-maquina-cover.png') }}" alt="" width="1774" height="887" decoding="async">
                    <span class="elongaciones-ring">
                        <strong><span class="sr-only">Elongación máxima</span>{{ $registro ? number_format($maximo, 2) . '%' : '—' }}</strong>
                    </span>
                    <span class="elongaciones-machine-state">{{ $etiqueta['detail'] }}</span>
                </span>

                @if ($registro)
                    @php
                        $lados = [
                            'Bombas' => [
                                'porcentaje' => $registro->bombas_porcentaje,
                                'base' => $registro->bombas_incremento_base_mm,
                                'revision' => $registro->bombas_variacion_revision_mm,
                            ],
                            'Vapor' => [
                                'porcentaje' => $registro->vapor_porcentaje,
                                'base' => $registro->vapor_incremento_base_mm,
                                'revision' => $registro->vapor_variacion_revision_mm,
                            ],
                        ];
                    @endphp
                    <span class="elongaciones-meter" aria-hidden="true"><span></span></span>
                    <span class="elongaciones-machine-values" id="elongaciones-lados-{{ $loop->iteration }}">
                        @foreach ($lados as $lado => $medicion)
                            <span class="elongaciones-machine-side">
                                <span class="elongaciones-machine-side-heading">{{ $lado }} <strong>{{ number_format($medicion['porcentaje'], 2) }}%</strong></span>
                                <span>Base <strong>{{ number_format($medicion['base'], 2) }} mm</strong></span>
                                <span>Rev. <strong>{{ $medicion['revision'] === null ? '—' : ($medicion['revision'] > 0 ? '+' : '') . number_format($medicion['revision'], 2) . ' mm' }}</strong></span>
                            </span>
                        @endforeach
                    </span>
                @endif

                <span class="elongaciones-machine-metadata" id="elongaciones-datos-{{ $loop->iteration }}">
                    <span>Hodómetro actual <strong>{{ $registro?->hodometro_formateado ?? '—' }}</strong></span>
                    <span>Proveedor <strong>{{ $registro?->proveedor_actual ?: '—' }}</strong></span>
                </span>

                <span class="elongaciones-machine-date" id="elongaciones-fecha-{{ $loop->iteration }}">
                    <i class="far fa-calendar" aria-hidden="true"></i>
                    <span>Última medición</span>
                    @include('elongaciones.partials.fecha-medicion', ['enTarjeta' => true])
                </span>
            </a>
        </article>
    @endforeach
</section>

<dialog id="elongaciones-history-dialog" class="elongaciones-panel elongaciones-history-dialog" aria-labelledby="elongaciones-history-dialog-title">
    <div class="elongaciones-history-dialog-heading">
        <h2 id="elongaciones-history-dialog-title" class="elongaciones-section-title" tabindex="-1">Historial de mediciones</h2>
        <form method="dialog">
            <button type="submit" class="create-action create-action--secondary" autofocus>Cerrar</button>
        </form>
    </div>
    <div class="elongaciones-history-dialog-body">
        <p class="elongaciones-muted" data-history-status role="status" hidden></p>
        <a class="create-action create-action--secondary" data-history-link hidden>Abrir historial de la lavadora</a>
        <div data-history-content></div>
    </div>
</dialog>

<div class="elongaciones-analysis">
    <section class="elongaciones-panel elongaciones-chart" aria-labelledby="elongaciones-trend-heading">
        <h2 id="elongaciones-trend-heading" class="elongaciones-section-title">
            <i class="fas fa-chart-line" aria-hidden="true"></i> Tendencia de elongación
        </h2>
        <p class="elongaciones-muted">Máximo entre bombas y vapor de las últimas 12 mediciones por línea.</p>
        @if ($series->isNotEmpty())
            <div class="elongaciones-chart-frame" hidden>
                <canvas id="elongaciones-trend" role="img" aria-labelledby="elongaciones-trend-heading"></canvas>
            </div>
            <p class="elongaciones-chart-empty" id="elongaciones-trend-fallback" role="status">La gráfica no está disponible. Consulta las mediciones en el historial.</p>
        @else
            <p class="elongaciones-chart-empty">No hay mediciones para el período seleccionado.</p>
        @endif
    </section>

    <div class="elongaciones-reference">
        <section class="elongaciones-panel elongaciones-limits" aria-labelledby="elongaciones-limits-heading">
            <h2 id="elongaciones-limits-heading" class="elongaciones-section-title">
                <i class="fas fa-lightbulb" aria-hidden="true"></i> Límites de referencia
            </h2>
            <dl>
                @foreach ($limites as $limite)
                    <div data-tone="{{ $limite['tone'] }}">
                        <dt>{{ $limite['label'] }}</dt>
                        <dd>{{ $limite['value'] }}</dd>
                    </div>
                @endforeach
            </dl>
        </section>
        <dl class="elongaciones-panel elongaciones-totals">
            <div>
                <i class="far fa-clock" aria-hidden="true"></i>
                <div>
                    <dt>Última actualización</dt>
                    <dd>{{ $ultimaMedicion?->format('d/m/Y H:i') ?? '—' }}</dd>
                </div>
            </div>
            <div>
                <i class="fas fa-list-ul" aria-hidden="true"></i>
                <div>
                    <dt>Registros del historial</dt>
                    <dd>{{ number_format($totalRegistros) }}</dd>
                </div>
            </div>
        </dl>
    </div>
</div>

@if ($series->isNotEmpty())
    @section('scripts')
        <script>
            (() => {
                const canvas = document.getElementById('elongaciones-trend');
                if (!canvas || typeof window.Chart !== 'function') return;

                const datasets = {{ \Illuminate\Support\Js::from($series) }};
                const colors = ['#047857', '#b45309', '#0369a1', '#be123c', '#6d28d9', '#0f766e', '#1d4ed8', '#c2410c'];
                const timeZone = {{ \Illuminate\Support\Js::from(config('app.timezone')) }};
                const dateTime = new Intl.DateTimeFormat('es-MX', { dateStyle: 'short', timeStyle: 'short', timeZone });
                const theme = getComputedStyle(canvas.closest('.elongaciones-dashboard'));
                const grid = { color: theme.getPropertyValue('--track').trim() };
                const text = theme.getPropertyValue('--muted').trim();
                const values = datasets.flatMap(({ data }) => data.map(({ x }) => x));
                const first = Math.min(...values);
                const last = Math.max(...values);
                const singleDatePadding = first === last ? 3600000 : 0;
                const axisDate = new Intl.DateTimeFormat('es-MX', {
                    ...(last - first < 86400000 ? { hour: '2-digit', minute: '2-digit' } : { day: '2-digit', month: '2-digit' }),
                    timeZone,
                });

                canvas.parentElement.hidden = false;
                new Chart(canvas, {
                    type: 'line',
                    data: {
                        datasets: datasets.map((series, index) => ({
                            ...series,
                            borderColor: colors[index % colors.length],
                            backgroundColor: colors[index % colors.length],
                            borderWidth: 2,
                            pointRadius: 3,
                            pointHoverRadius: 5,
                        })),
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        interaction: { intersect: false, mode: 'nearest' },
                        scales: {
                            x: {
                                type: 'linear',
                                min: first - singleDatePadding,
                                max: last + singleDatePadding,
                                grid,
                                ticks: { color: text, maxTicksLimit: 7, callback: value => axisDate.format(value) },
                            },
                            y: {
                                beginAtZero: true,
                                suggestedMax: 2,
                                grid,
                                ticks: { color: text, maxTicksLimit: 5, callback: value => `${value.toFixed(1)}%` },
                            },
                        },
                        plugins: {
                            legend: { align: 'start', labels: { color: text, usePointStyle: true, boxWidth: 8 } },
                            tooltip: {
                                backgroundColor: theme.getPropertyValue('--surface').trim(),
                                titleColor: text,
                                bodyColor: text,
                                borderColor: grid.color,
                                borderWidth: 1,
                                callbacks: {
                                    title: items => dateTime.format(items[0].parsed.x),
                                    label: item => `${item.dataset.label} · ${item.parsed.y.toFixed(2)}%`,
                                },
                            },
                        },
                    },
                });
                document.getElementById('elongaciones-trend-fallback').hidden = true;
            })();
        </script>
    @endsection
@endif
