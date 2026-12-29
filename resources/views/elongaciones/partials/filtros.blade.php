@php
    $fechaInicial = $desde ? \Carbon\CarbonImmutable::parse($desde)->format('d/m/Y') : null;
    $fechaFinal = $hasta ? \Carbon\CarbonImmutable::parse($hasta)->format('d/m/Y') : null;
    $textoFechas = match (true) {
        $fechaInicial && $fechaFinal => "$fechaInicial – $fechaFinal",
        $fechaInicial !== null => "Desde $fechaInicial",
        $fechaFinal !== null => "Hasta $fechaFinal",
        default => 'Filtros y fechas',
    };
    $hayFiltros = request()->anyFilled(['linea', 'estado', 'cadena_ciclo_id', 'proveedor', 'fecha_desde', 'fecha_hasta']);
@endphp

<details class="elongaciones-filter" @if ($errors->hasAny(['fecha_desde', 'fecha_hasta'])) open @endif>
    <summary class="create-action create-action--secondary">
        <i class="far fa-calendar" aria-hidden="true"></i> {{ $textoFechas }}
        @if ($hayFiltros)
            <i class="fas fa-filter elongaciones-filter-active" title="Filtros activos" aria-label="Filtros activos"></i>
        @endif
        <i class="fas fa-chevron-down elongaciones-filter-caret" aria-hidden="true"></i>
    </summary>

    <form class="elongaciones-panel elongaciones-filter-form" method="GET" action="{{ route('elongaciones.index') }}" data-auto-filter-form>
        <label for="fecha_desde">
            Desde
            <input type="date" id="fecha_desde" name="fecha_desde" value="{{ old('fecha_desde', $desde) }}" data-auto-filter-ignore>
            @error('fecha_desde') <small role="alert">{{ $message }}</small> @enderror
        </label>
        <label for="fecha_hasta">
            Hasta
            <input type="date" id="fecha_hasta" name="fecha_hasta" value="{{ old('fecha_hasta', $hasta) }}" data-auto-filter-ignore>
            @error('fecha_hasta') <small role="alert">{{ $message }}</small> @enderror
        </label>
        <label for="linea">
            Línea
            <select name="linea" id="linea">
                <option value="">Todas las líneas</option>
                @foreach ($lineas as $linea)
                    <option value="{{ $linea }}" @selected(request('linea') === $linea)>{{ $linea }}</option>
                @endforeach
            </select>
        </label>
        <label for="estado">
            Estado
            <select name="estado" id="estado">
                <option value="">Todos</option>
                <option value="normal" @selected(request('estado') === 'normal')>Normal</option>
                <option value="comprar" @selected(request('estado') === 'comprar')>En compra</option>
                <option value="cambio" @selected(request('estado') === 'cambio')>Cambio requerido</option>
            </select>
        </label>
        <label for="cadena_ciclo_id">
            Ciclo
            <select name="cadena_ciclo_id" id="cadena_ciclo_id">
                <option value="">Todos</option>
                @foreach ($ciclos as $ciclo)
                    <option value="{{ $ciclo->id }}" @selected((string) request('cadena_ciclo_id') === (string) $ciclo->id)>
                        {{ $ciclo->codigo }} | {{ $ciclo->proveedor }}
                    </option>
                @endforeach
            </select>
        </label>
        <label for="proveedor">
            Proveedor
            <input type="text" id="proveedor" name="proveedor" value="{{ request('proveedor') }}" placeholder="Buscar proveedor">
        </label>
        <div class="elongaciones-filter-actions">
            @if ($hayFiltros)
                <a href="{{ route('elongaciones.index') }}" class="create-action create-action--secondary">Limpiar</a>
            @endif
            <button type="submit" class="create-action">Aplicar filtros</button>
        </div>
    </form>
</details>
