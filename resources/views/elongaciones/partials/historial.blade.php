@if ($elongaciones->count() > 0)
    <div class="overflow-x-auto">
        <table class="elongaciones-table">
            <thead>
                <tr>
                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Fecha</th>
                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Línea</th>
                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Proveedor</th>
                    <th class="px-2 py-3 text-left text-xs font-medium leading-tight text-gray-500 uppercase sm:px-4">Hodómetro</th>
                    <th class="px-2 py-3 text-left text-xs font-medium leading-tight text-gray-500 uppercase sm:px-4">Horas trabajadas</th>
                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Lado Bombas</th>
                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Lado Vapor</th>
                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Estado</th>
                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Acciones</th>
                </tr>
            </thead>
            <tbody>
                @php
                    $tonosMedicion = ['normal' => 'normal', 'comprar' => 'alerta', 'cambio' => 'critico'];
                    $textosEstado = ['normal' => 'NORMAL', 'alerta' => 'COMPRA', 'critico' => 'CAMBIO'];
                    $limiteCambio = \App\Models\Elongacion::LIMITE_CAMBIO;
                @endphp
                @foreach($elongaciones as $registro)
                    @php
                        $bombasTono = $tonosMedicion[$registro->estado_bombas];
                        $vaporTono = $tonosMedicion[$registro->estado_vapor];
                        $estado = $registro->estado_general;
                        $bombasBarraWidth = min(100, max(0, ($registro->bombas_porcentaje / $limiteCambio) * 100));
                        $vaporBarraWidth = min(100, max(0, ($registro->vapor_porcentaje / $limiteCambio) * 100));
                        $bombasVariacion = $registro->bombas_variacion_revision_mm;
                        $vaporVariacion = $registro->vapor_variacion_revision_mm;
                        $bombasVariacionTexto = $bombasVariacion === null ? '1ra revisión' : (($bombasVariacion > 0 ? '+' : '') . number_format($bombasVariacion, 2) . ' mm');
                        $vaporVariacionTexto = $vaporVariacion === null ? '1ra revisión' : (($vaporVariacion > 0 ? '+' : '') . number_format($vaporVariacion, 2) . ' mm');
                        $bombasVariacionColor = $bombasVariacion === null ? 'text-gray-400' : ($bombasVariacion > 0 ? 'text-red-500' : ($bombasVariacion < 0 ? 'text-emerald-600' : 'text-slate-500'));
                        $vaporVariacionColor = $vaporVariacion === null ? 'text-gray-400' : ($vaporVariacion > 0 ? 'text-red-500' : ($vaporVariacion < 0 ? 'text-emerald-600' : 'text-slate-500'));
                    @endphp
                    <tr>
                        <td class="px-4 py-3 whitespace-nowrap text-sm text-gray-900">
                            @include('elongaciones.partials.fecha-medicion')
                        </td>
                        <td class="px-4 py-3 whitespace-nowrap">
                            <span class="elongaciones-status" data-tone="blue">{{ $registro->linea }}</span>
                        </td>
                        <td class="px-4 py-3 whitespace-nowrap text-sm text-gray-700">{{ $registro->proveedor_actual ?? '-' }}</td>
                        <td class="px-2 py-3 align-top text-sm text-gray-900 sm:px-4">
                            <div class="min-w-[4.75rem] max-w-[5.75rem] leading-tight sm:min-w-[6rem] sm:max-w-none">
                                <span class="block text-[10px] font-semibold uppercase text-gray-400 sm:hidden">Hodómetro</span>
                                <span class="block break-words font-medium">{{ $registro->hodometro_formateado ?? '-' }}</span>
                            </div>
                        </td>
                        <td class="px-2 py-3 align-top text-sm text-gray-900 sm:px-4">
                            <div class="min-w-[4.75rem] max-w-[5.75rem] leading-tight sm:min-w-[6rem] sm:max-w-none">
                                <span class="block text-[10px] font-semibold uppercase text-gray-400 sm:hidden">Horas trabajadas</span>
                                <span class="block break-words font-medium">{{ $registro->hodometro_ciclo_formateado ?? '-' }}</span>
                            </div>
                        </td>
                        <td class="px-4 py-3">
                            <div class="flex flex-col gap-1 min-w-[110px]">
                                <div class="elongaciones-table-reading" data-tone="{{ $bombasTono }}">
                                    <strong>{{ number_format($registro->bombas_porcentaje, 2) }}%</strong>
                                    <div class="elongaciones-table-meter" aria-hidden="true"><span style="width: {{ $bombasBarraWidth }}%"></span></div>
                                </div>
                                <div class="text-[11px] text-gray-500 leading-tight">Base: +{{ number_format($registro->bombas_incremento_base_mm, 2) }} mm</div>
                                <div class="text-[11px] leading-tight {{ $bombasVariacionColor }}">Rev.: {{ $bombasVariacionTexto }}</div>
                            </div>
                        </td>
                        <td class="px-4 py-3">
                            <div class="flex flex-col gap-1 min-w-[110px]">
                                <div class="elongaciones-table-reading" data-tone="{{ $vaporTono }}">
                                    <strong>{{ number_format($registro->vapor_porcentaje, 2) }}%</strong>
                                    <div class="elongaciones-table-meter" aria-hidden="true"><span style="width: {{ $vaporBarraWidth }}%"></span></div>
                                </div>
                                <div class="text-[11px] text-gray-500 leading-tight">Base: +{{ number_format($registro->vapor_incremento_base_mm, 2) }} mm</div>
                                <div class="text-[11px] leading-tight {{ $vaporVariacionColor }}">Rev.: {{ $vaporVariacionTexto }}</div>
                            </div>
                        </td>
                        <td class="px-4 py-3 whitespace-nowrap">
                            <span class="elongaciones-status" data-tone="{{ $estado }}">{{ $textosEstado[$estado] }}</span>
                        </td>
                        <td class="px-4 py-3 whitespace-nowrap text-sm font-medium">
                            <div class="flex items-center gap-3">
                                <a href="{{ route('elongaciones.show', $registro) }}" class="text-blue-600 hover:text-blue-900" title="Ver detalle"><i class="fas fa-eye"></i></a>
                                @if($registro->cadenaCiclo)
                                    <a href="{{ route('elongaciones.ciclos.show', $registro->cadenaCiclo) }}" class="text-slate-700 hover:text-slate-900" title="Ver historial del ciclo"><i class="fas fa-link"></i></a>
                                @endif
                                <form action="{{ route('elongaciones.destroy', $registro) }}" method="POST" class="inline" onsubmit="return confirm('¿Eliminar este registro permanentemente?')">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="text-red-600 hover:text-red-900" title="Eliminar"><i class="fas fa-trash"></i></button>
                                </form>
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @if ($elongaciones->hasPages())
        <div class="elongaciones-pagination" data-elongaciones-history-pagination>{{ $elongaciones->links() }}</div>
    @endif
@else
    <p class="elongaciones-chart-empty">No hay registros que coincidan con la selección.</p>
@endif
