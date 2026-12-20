<form method="get" action="{{ $action }}" id="records-search">
    <div id="records-filters"></div>
    <button type="button" id="add-records-filter" aria-label="Add filter">+ Add field</button>
    <button>Search (all conditions)</button> <a href="{{ $clearAction ?? $action }}">Clear</a>
    <noscript>Enable JavaScript to use contextual search controls.</noscript>
</form>
