{{--
    The laptop keyboard-hint bar (design 1c–1f footers). Hidden below xl by
    the stylesheet, and js/staff/shortcuts.js binds the keys only at that
    width too, so a tablet never has a hidden shortcut it cannot discover.

    Each page declares the hints that apply to it; pages that declare none get
    no bar.
--}}
@hasSection('shortcuts')
    <div class="ml-shortcuts">
        @yield('shortcuts')
    </div>
@endif
