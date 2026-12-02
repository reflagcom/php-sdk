@flag('dashboard-ai-summary')
    <x-ai-summary />
@elseflag('dashboard-summary')
    <x-summary />
@endflag

@unlessflag('hide-onboarding')
    <x-onboarding />
@endflag

<script>
    // Client-visible flags for @reflag/browser-sdk v2 (or React/Vue).
    window.reflagBootstrap = @reflagBootstrap;
</script>
