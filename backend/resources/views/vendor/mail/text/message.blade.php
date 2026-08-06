<x-mail::layout>
    {{-- Header --}}
    <x-slot:header>
        <x-mail::header :url="config('app.url')">
            {{ config('app.name') }}
        </x-mail::header>
    </x-slot:header>

    {{-- Body --}}
    {{ $slot }}

    {{-- Subcopy --}}
    @isset($subcopy)
        <x-slot:subcopy>
            <x-mail::subcopy>
                {{ $subcopy }}
            </x-mail::subcopy>
        </x-slot:subcopy>
    @endisset

    {{-- Footer --}}
    <x-slot:footer>
        <x-mail::footer>
            {{-- In accordance with Section 7(b) of the AGPL, we ask that you retain the "Powered by Hi.Events" notice. --}}
            {{-- Tikety note: Section 7(b) permits rewording this attribution. The https://hi.events --}}
            {{-- URL is REQUIRED and must not be removed or repointed. --}}
            © {{ date('Y') }} {{ config('app.name') }}. @lang('All rights reserved.')
            Powered by {{ config('app.name') }}, based on Hi.Events (https://hi.events)
        </x-mail::footer>
    </x-slot:footer>
</x-mail::layout>
