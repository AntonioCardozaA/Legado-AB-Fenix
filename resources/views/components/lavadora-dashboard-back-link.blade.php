@props(['label' => 'Volver'])

<a href="{{ route('lavadora.dashboard') }}"
   class="flex shrink-0 items-center gap-2 px-4 py-2 text-gray-600 hover:text-gray-900
          bg-gray-100 hover:bg-gray-200 rounded-lg transition-all duration-300 group">
    <svg class="w-5 h-5 group-hover:-translate-x-1 transition-transform"
         fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
              d="M10 19l-7-7m0 0l7-7m-7 7h18"/>
    </svg>
    <span class="font-medium">{{ $label }}</span>
</a>
