@php
    $pageTitle = $title.' | MediFlow';
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow, noarchive">
    <title>{{ $pageTitle }}</title>
    <style>
        :root {
            color-scheme: light;
            font-family: Inter, ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
        }
        * { box-sizing: border-box; }
        body {
            min-height: 100vh;
            margin: 0;
            background:
                radial-gradient(circle at 15% 20%, rgba(56, 189, 248, .14), transparent 32rem),
                radial-gradient(circle at 85% 75%, rgba(37, 99, 235, .12), transparent 30rem),
                #f8fafc;
            color: #0f172a;
        }
        main {
            display: grid;
            min-height: 100vh;
            place-items: center;
            padding: 2rem 1rem;
        }
        .shell {
            width: min(100%, 42rem);
            text-align: center;
        }
        .brand {
            display: inline-flex;
            align-items: center;
            gap: .75rem;
            margin-bottom: 1.75rem;
            color: #0f172a;
            text-decoration: none;
        }
        .brand img {
            width: 2.75rem;
            height: 2.75rem;
            border-radius: .85rem;
            box-shadow: 0 8px 24px -14px rgba(15, 23, 42, .55);
        }
        .brand strong {
            display: block;
            font-size: 1.15rem;
            letter-spacing: -.02em;
        }
        .brand small {
            display: block;
            margin-top: .12rem;
            color: #64748b;
            font-size: .72rem;
        }
        .card {
            border: 1px solid #e2e8f0;
            border-radius: 1.75rem;
            background: rgba(255, 255, 255, .96);
            padding: clamp(1.6rem, 5vw, 3.25rem);
            box-shadow: 0 28px 70px -42px rgba(15, 23, 42, .55);
        }
        .icon {
            display: grid;
            width: 5rem;
            height: 5rem;
            margin: 0 auto;
            place-items: center;
            border-radius: 1.5rem;
            background: #eff6ff;
            color: #2563eb;
            box-shadow: 0 0 0 .5rem rgba(239, 246, 255, .75);
        }
        .icon svg { width: 2.5rem; height: 2.5rem; }
        .eyebrow {
            margin: 1.9rem 0 0;
            color: #2563eb;
            font-size: .75rem;
            font-weight: 800;
            letter-spacing: .16em;
            text-transform: uppercase;
        }
        h1 {
            margin: .75rem auto 0;
            max-width: 34rem;
            font-size: clamp(1.8rem, 5vw, 2.6rem);
            line-height: 1.12;
            letter-spacing: -.035em;
        }
        .message {
            max-width: 33rem;
            margin: 1rem auto 0;
            color: #64748b;
            font-size: 1rem;
            line-height: 1.7;
        }
        .status {
            margin: 1.35rem 0 0;
            color: #94a3b8;
            font-size: .75rem;
            font-weight: 700;
            letter-spacing: .12em;
        }
        .action {
            display: inline-flex;
            min-height: 2.9rem;
            align-items: center;
            justify-content: center;
            margin-top: 2rem;
            border-radius: .8rem;
            background: #2563eb;
            padding: .75rem 1.4rem;
            color: #fff;
            font-size: .9rem;
            font-weight: 750;
            text-decoration: none;
            box-shadow: 0 10px 24px -14px rgba(37, 99, 235, .8);
        }
        .action:hover { background: #1d4ed8; }
        .action:focus-visible,
        .brand:focus-visible {
            outline: 3px solid rgba(37, 99, 235, .35);
            outline-offset: 4px;
        }
        .help {
            margin: 1.35rem 0 0;
            color: #94a3b8;
            font-size: .78rem;
            line-height: 1.6;
        }
        @media (max-width: 30rem) {
            main { padding: 1rem; }
            .card { border-radius: 1.3rem; }
        }
    </style>
</head>
<body>
    <main>
        <div class="shell">
            <a class="brand" href="{{ url('/') }}" aria-label="Ir al inicio de MediFlow">
                <img src="{{ asset('academico.svg') }}" alt="">
                <span>
                    <strong>MediFlow</strong>
                    <small>Gesti&oacute;n cl&iacute;nica segura</small>
                </span>
            </a>

            <section class="card" aria-labelledby="error-title">
                <span class="icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 3 5 6v5c0 4.6 2.8 8.6 7 10 4.2-1.4 7-5.4 7-10V6l-7-3Z" />
                        <path stroke-linecap="round" d="M12 8v5m0 3h.01" />
                    </svg>
                </span>
                <p class="eyebrow">{{ $eyebrow }}</p>
                <h1 id="error-title">{{ $title }}</h1>
                <p class="message">{{ $message }}</p>
                <p class="status" aria-label="C&oacute;digo de estado HTTP {{ $statusCode }}">HTTP {{ $statusCode }}</p>
                <a class="action" href="{{ url('/') }}">Volver al inicio</a>
                <p class="help">Si el problema contin&uacute;a, contacta al administrador de tu organizaci&oacute;n.</p>
            </section>
        </div>
    </main>
</body>
</html>
