@auth
    <script
        defer
        src="{{ asset('js/user-presence.js') }}?v={{ filemtime(public_path('js/user-presence.js')) }}"
        data-heartbeat-url="{{ route('presence.touch', absolute: false) }}"
        data-csrf-token="{{ csrf_token() }}"
    ></script>
@endauth
