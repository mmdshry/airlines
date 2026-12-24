@if ($paginator->hasPages())
    <nav role="navigation" aria-label="صفحه‌بندی" class="flex flex-col sm:flex-row items-center justify-between gap-3 pt-2 text-xs">
        <div class="text-base-content/70">
            نمایش
            <span class="font-bold text-base-content tabular-nums-ltr">{{ $paginator->firstItem() }}</span>
            تا
            <span class="font-bold text-base-content tabular-nums-ltr">{{ $paginator->lastItem() }}</span>
            از
            <span class="font-bold text-base-content tabular-nums-ltr">{{ $paginator->total() }}</span>
            مدل هواپیما
        </div>

        <div class="join">
            @if ($paginator->onFirstPage())
                <button type="button" disabled class="join-item btn btn-sm btn-disabled min-h-[44px] min-w-[44px]" aria-label="صفحه قبلی">قبلی</button>
            @else
                <button type="button" wire:click="previousPage('{{ $paginator->getPageName() }}')" wire:loading.attr="disabled" class="join-item btn btn-sm bg-base-100 border-base-300 hover:bg-base-200 min-h-[44px] min-w-[44px]" aria-label="صفحه قبلی">قبلی</button>
            @endif

            @foreach ($elements as $element)
                @if (is_string($element))
                    <button type="button" disabled class="join-item btn btn-sm btn-disabled hidden sm:inline-flex min-h-[44px] min-w-[44px]">{{ $element }}</button>
                @endif

                @if (is_array($element))
                    @foreach ($element as $page => $url)
                        @if ($page == $paginator->currentPage())
                            <button type="button" aria-current="page" class="join-item btn btn-sm btn-warning text-slate-950 font-black tabular-nums-ltr min-h-[44px] min-w-[44px]">{{ $page }}</button>
                        @else
                            <button type="button" wire:click="gotoPage({{ $page }}, '{{ $paginator->getPageName() }}')" wire:loading.attr="disabled" class="join-item btn btn-sm bg-base-100 border-base-300 hover:bg-base-200 hidden sm:inline-flex tabular-nums-ltr min-h-[44px] min-w-[44px]" aria-label="صفحه {{ $page }}">{{ $page }}</button>
                        @endif
                    @endforeach
                @endif
            @endforeach

            @if ($paginator->hasMorePages())
                <button type="button" wire:click="nextPage('{{ $paginator->getPageName() }}')" wire:loading.attr="disabled" class="join-item btn btn-sm bg-base-100 border-base-300 hover:bg-base-200 min-h-[44px] min-w-[44px]" aria-label="صفحه بعدی">بعدی</button>
            @else
                <button type="button" disabled class="join-item btn btn-sm btn-disabled min-h-[44px] min-w-[44px]" aria-label="صفحه بعدی">بعدی</button>
            @endif
        </div>
    </nav>
@endif
