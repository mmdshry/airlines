@props(['airline', 'compact' => false])

@if($airline && $airline->is_ai)
    @php
        $personaText = $compact
            ? ($airline->ai_persona?->shortTagFa() ?? 'AI')
            : ($airline->ai_persona?->labelFa() ?? 'هوش مصنوعی');
        $diffText = $airline->ai_difficulty?->labelFa() ?? 'حرفه‌ای';
        $diffClass = $airline->ai_difficulty?->badgeClass() ?? 'badge-info';
    @endphp
    <span class="inline-flex items-center gap-1 flex-wrap align-middle">
        <span class="badge badge-xs font-black {{ $diffClass }}">AI • {{ $diffText }}</span>
        <span class="badge badge-xs badge-outline border-base-content/30 text-base-content/80 font-semibold">{{ $personaText }}</span>
    </span>
@endif
