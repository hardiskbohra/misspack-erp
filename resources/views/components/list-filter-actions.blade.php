@props([
    'formId',
    'drawer',
    'count' => 0,
    'searchName' => null,
    'searchValue' => '',
    'searchPlaceholder' => 'Search this list',
    'searchLabel' => 'Search this list',
    'searchMaxLength' => null,
    'searchId' => null,
    'searchAttributes' => [],
    'filterLabel' => 'Filters',
])

<div class="list-topbar-controls">
    @if ($searchName)
        @php($searchId = $searchId ?: $formId.'Search')
        <div class="list-topbar-search" role="search">
            <label class="sr-only" for="{{ $searchId }}">{{ $searchLabel }}</label>
            <input class="master-input" id="{{ $searchId }}" type="search" name="{{ $searchName }}"
                value="{{ $searchValue }}" placeholder="{{ $searchPlaceholder }}"
                aria-label="{{ $searchLabel }}" form="{{ $formId }}"
                @if($searchMaxLength) maxlength="{{ $searchMaxLength }}" @endif
                @foreach($searchAttributes as $attribute => $value) {{ $attribute }}="{{ $value }}" @endforeach>
            <button class="list-topbar-search-submit" type="submit" form="{{ $formId }}"
                aria-label="{{ $searchLabel }}" title="{{ $searchLabel }}">
                <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
            </button>
        </div>
    @endif
    <x-filter-trigger :drawer="$drawer" :label="$filterLabel" :count="$count" icon-only />
</div>
