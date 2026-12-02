<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Reflag Laravel example</title>
    <style>
        body { font: 16px/1.5 system-ui, sans-serif; max-width: 40rem; margin: 3rem auto; padding: 0 1rem; }
        .box { padding: 1rem; border-radius: .5rem; margin: 1rem 0; }
        .on { background: #e6f7ec; } .off { background: #f3f3f3; }
        code, pre { background: #f6f6f6; padding: .1rem .3rem; border-radius: .25rem; }
        pre { padding: 1rem; overflow: auto; }
    </style>
</head>
<body>
    <h1>Reflag Laravel example</h1>

    @flag('new-dashboard', $context)
        <div class="box on"><strong>new-dashboard</strong> is on: here's the new dashboard.</div>
    @elseflag('demo-flag', $context)
        <div class="box on"><strong>demo-flag</strong> is on (and <code>new-dashboard</code> is off).</div>
    @else
        <div class="box off">Both flags are off.</div>
    @endflag

    <p>Theme from a multivariate flag: <code>{{ Reflag::getFlag('theme', 'light', $context) }}</code></p>

    <p>Change the context with query parameters, for example
        <a href="/?user[id]=user-123&company[id]=acme&company[plan]=enterprise"><code>?company[plan]=enterprise</code></a>.
        JSON endpoints are listed at <a href="/api"><code>/api</code></a>.</p>

    <h2>Browser bootstrap</h2>
    <p>Client-visible flags, ready for <code>@reflag/browser-sdk</code>, React or Vue:</p>
    <pre id="bootstrap"></pre>
    <script>
        window.reflagBootstrap = @reflagBootstrap($context);
        document.getElementById('bootstrap').textContent = JSON.stringify(window.reflagBootstrap, null, 2);
    </script>
</body>
</html>
