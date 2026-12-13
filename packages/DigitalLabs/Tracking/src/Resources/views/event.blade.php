{{--
    Queues one shopping event for the runtime script (tracking::runtime), which sends it once the
    store's Meta pixel and Google tag have loaded. Pushed to the scripts stack: the page's own hooks
    can sit inside a Vue template, where a script would not run.
--}}
@push('scripts')
    <script>
        (window.qubixTrackQueue = window.qubixTrackQueue || []).push([@json($event), @json($payload)]);
    </script>
@endpush
