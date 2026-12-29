@php
    $estadoFecha = $registro && in_array($registro->id, $latestAlertableRecordIds ?? [], true)
        ? $registro->revision_status
        : 'normal';
    $muestraAviso = $estadoFecha !== 'normal';
@endphp

<span class="elongacion-reading-date">
    <span data-elongacion-alert="{{ $muestraAviso ? $estadoFecha : 'none' }}"
        @if ($muestraAviso)
            class="elongacion-date-alert elongacion-date-alert--{{ str_replace('_', '-', $estadoFecha) }} elongacion-date-alert--pulse-{{ $estadoFecha === 'overdue' ? 'strong' : 'soft' }}"
            data-tooltip="Se necesita nuevo registro de elongaci&oacute;n"
            title="Se necesita nuevo registro de elongaci&oacute;n"
            @unless ($enTarjeta ?? false) tabindex="0" @endunless
        @endif
    >
        @if ($muestraAviso)
            <i class="fas fa-triangle-exclamation text-xs" aria-hidden="true"></i>
        @endif
        @if ($registro?->created_at)
            <time datetime="{{ $registro->created_at->toIso8601String() }}">{{ $registro->created_at->format('d/m/Y H:i') }}</time>
        @else
            <span>—</span>
        @endif
    </span>
    @if ($muestraAviso)
        <span class="elongacion-date-note" data-tone="{{ $estadoFecha === 'overdue' ? 'critico' : 'alerta' }}">{{ $registro->revision_status_label }}</span>
    @endif
</span>
