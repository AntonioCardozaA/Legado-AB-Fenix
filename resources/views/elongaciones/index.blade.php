@extends('layouts.app')

@section('title', isset($lineaHistorial) ? 'Historial de mediciones de ' . $lineaHistorial : 'Historial de Elongaciones')

@section('content')
<link rel="stylesheet" href="{{ asset('css/elongaciones.css') }}?v={{ substr(hash_file('sha256', public_path('css/elongaciones.css')), 0, 12) }}">
<style>
    .elongacion-date-alert {
        position: relative;
        display: inline-flex;
        align-items: center;
        gap: 0.45rem;
        padding: 0.45rem 0.7rem;
        border-radius: 0.85rem;
        font-weight: 700;
        line-height: 1.1;
        cursor: help;
        transition: transform 0.2s ease, box-shadow 0.2s ease;
    }

    .elongacion-date-alert:hover {
        transform: translateY(-1px);
    }

    .elongacion-date-alert--upcoming,
    .elongacion-date-alert--due-today {
        color: #9a3412;
        background: #fff7ed;
        box-shadow: inset 0 0 0 1px rgba(249, 115, 22, 0.28), 0 10px 18px rgba(249, 115, 22, 0.12);
    }

    .elongacion-date-alert--overdue {
        color: #b91c1c;
        background: #fef2f2;
        box-shadow: inset 0 0 0 1px rgba(239, 68, 68, 0.32), 0 12px 22px rgba(239, 68, 68, 0.16);
    }

    .elongacion-date-alert--pulse-soft {
        animation: elongacionPulseSoft 1.8s ease-in-out infinite;
    }

    .elongacion-date-alert--pulse-strong {
        animation: elongacionPulseStrong 1.05s ease-in-out infinite;
    }

    .elongacion-date-alert[data-tooltip]::before,
    .elongacion-date-alert[data-tooltip]::after {
        position: absolute;
        left: 50%;
        opacity: 0;
        pointer-events: none;
        transition: opacity 0.18s ease, transform 0.18s ease;
        z-index: 20;
    }

    .elongacion-date-alert[data-tooltip]::before {
        content: "";
        bottom: calc(100% + 4px);
        transform: translateX(-50%) translateY(4px);
        border-width: 6px;
        border-style: solid;
        border-color: #cbd5e1 transparent transparent transparent;
    }

    .elongacion-date-alert[data-tooltip]::after {
        content: attr(data-tooltip);
        bottom: calc(100% + 14px);
        transform: translateX(-50%) translateY(4px);
        min-width: 12rem;
        max-width: 16rem;
        padding: 0.55rem 0.7rem;
        border-radius: 0.75rem;
        border: 1px solid #cbd5e1;
        background: #fff;
        color: #17233b;
        box-shadow: 0 4px 12px #0f172a1a;
        font-size: 0.72rem;
        font-weight: 600;
        text-align: center;
        white-space: normal;
        box-shadow: 0 14px 28px rgba(15, 23, 42, 0.22);
    }

    .elongacion-date-alert[data-tooltip]:hover::before,
    .elongacion-date-alert[data-tooltip]:hover::after,
    .elongacion-date-alert[data-tooltip]:focus-visible::before,
    .elongacion-date-alert[data-tooltip]:focus-visible::after,
    .elongaciones-machine-summary:focus-visible .elongacion-date-alert[data-tooltip]::before,
    .elongaciones-machine-summary:focus-visible .elongacion-date-alert[data-tooltip]::after {
        opacity: 1;
        transform: translateX(-50%) translateY(0);
    }

    .elongacion-reading-date {
        display: inline-flex;
        flex-direction: column;
        align-items: flex-start;
        gap: 0.25rem;
    }

    .elongacion-date-note {
        color: var(--tone);
        font-size: 0.68rem;
        font-weight: 700;
        letter-spacing: 0.01em;
    }

    @keyframes elongacionPulseSoft {
        0%, 100% {
            transform: scale(1);
            box-shadow: inset 0 0 0 1px rgba(249, 115, 22, 0.28), 0 10px 18px rgba(249, 115, 22, 0.12);
        }

        50% {
            transform: scale(1.025);
            box-shadow: inset 0 0 0 1px rgba(249, 115, 22, 0.4), 0 14px 24px rgba(249, 115, 22, 0.2);
        }
    }

    @keyframes elongacionPulseStrong {
        0%, 100% {
            transform: scale(1);
            box-shadow: inset 0 0 0 1px rgba(239, 68, 68, 0.32), 0 12px 22px rgba(239, 68, 68, 0.16);
        }

        50% {
            transform: scale(1.045);
            box-shadow: inset 0 0 0 1px rgba(220, 38, 38, 0.46), 0 16px 28px rgba(220, 38, 38, 0.26);
        }
    }

    @media (prefers-reduced-motion: reduce) {
        .elongacion-date-alert { animation: none; transition: none; }
    }
</style>
<div class="elongaciones-dashboard">
    @isset ($lineaHistorial)
        <section class="elongaciones-panel elongaciones-history" aria-labelledby="elongaciones-history-heading">
            <div class="elongaciones-history-heading">
                <h1 id="elongaciones-history-heading" class="elongaciones-section-title">Historial de mediciones de {{ $lineaHistorial }}</h1>
                <a href="{{ route('elongaciones.index', request()->except(['historial', 'page'])) }}" class="create-action create-action--secondary">Volver al panel</a>
            </div>
            @include('elongaciones.partials.historial')
        </section>
    @else
        <header class="elongaciones-header">
            <div class="elongaciones-heading">
                <i class="fas fa-clock-rotate-left" aria-hidden="true"></i>
                <h1>Historial de elongaciones</h1>
            </div>

            <div class="elongaciones-actions">
                <div class="elongaciones-back"><x-lavadora-dashboard-back-link /></div>
                @include('elongaciones.partials.filtros')
                <a href="{{ route('elongaciones.ciclos.comparacion', ['linea' => request('linea')]) }}" class="create-action create-action--secondary">
                    <i class="fas fa-scale-balanced" aria-hidden="true"></i> Comparar ciclos
                </a>
                @if (auth()->user()?->hasRole(\App\Models\User::ROLE_ADMIN))
                    <a href="{{ route('elongaciones.alertas-whatsapp.index') }}" class="create-action create-action--success">
                        <i class="fab fa-whatsapp" aria-hidden="true"></i> Alertas WhatsApp
                    </a>
                @endif
                <a href="{{ route('elongaciones.create') }}" class="create-action">
                    <i class="fas fa-circle-plus" aria-hidden="true"></i> Nuevo registro
                </a>
            </div>
        </header>

        @include('elongaciones.partials.panel')
        <script defer src="{{ asset('js/elongaciones-historial.js') }}?v={{ substr(hash_file('sha256', public_path('js/elongaciones-historial.js')), 0, 12) }}"></script>
    @endisset
</div>
@endsection
