<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
    @switch($value)
        @case('patient')
            <circle cx="12" cy="8" r="3.3"/><path d="M5 20v-1.4a6.9 6.9 0 0 1 14 0V20"/>
            @break
        @case('doctor')
            <path d="M5 3H3.5v5a5 5 0 0 0 10 0V3H12M8.5 13v2a5 5 0 0 0 10 0v-2.3"/><circle cx="18.5" cy="10.5" r="2.2"/>
            @break
        @case('private_doctor')
            <rect x="3" y="7" width="18" height="13.5" rx="2.5"/><path d="M8 7V5.5A1.5 1.5 0 0 1 9.5 4h5A1.5 1.5 0 0 1 16 5.5V7m-4 4v5m-2.5-2.5h5"/>
            @break
        @case('clinic')
            <path d="M4 21V6.5A1.5 1.5 0 0 1 5.5 5H9V3h6v2h3.5A1.5 1.5 0 0 1 20 6.5V21M2.5 21h19M10 21v-5h4v5m-2-13v5m-2.5-2.5h5"/>
            @break
        @case('laborant')
            <path d="M8.3 3.5h7.4M10 3.5v6.8L4.6 18a1.7 1.7 0 0 0 1.4 2.6h12a1.7 1.7 0 0 0 1.4-2.6L14 10.3V3.5M7.6 14h8.8"/><circle cx="11" cy="17.3" r=".6"/>
            @break
        @case('registrar')
            <rect x="5" y="5" width="14" height="16" rx="2"/><rect x="9" y="3" width="6" height="4" rx="1"/><path d="M8.5 11h7m-7 3.5h7m-7 3.5H13"/>
            @break
    @endswitch
</svg>
