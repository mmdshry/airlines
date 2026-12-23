@props(['messages'])

@if ($messages)
    <ul {{ $attributes->merge(['class' => 'text-xs font-medium text-red-700 dark:text-rose-400 space-y-1 mt-1.5']) }} role="alert">
        @foreach ((array) $messages as $message)
            <li class="flex items-start gap-1.5">
                <x-icon name="alert" class="w-3.5 h-3.5 shrink-0 mt-0.5" />
                <span>{{ $message }}</span>
            </li>
        @endforeach
    </ul>
@endif
