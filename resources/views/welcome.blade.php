<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>MediFlow académico</title>
    @vite('resources/css/app.css')
</head>
<body class="bg-slate-50 text-slate-900">
    <main class="mx-auto max-w-xl p-8">
        <img src="{{ asset('academico.svg') }}" alt="" width="56" height="56" class="mb-6">
        <h1 class="text-3xl font-bold">MediFlow académico</h1>
        <p class="my-4">Entorno local de evaluación. Utiliza únicamente datos ficticios.</p>
        <a class="font-semibold underline" href="{{ route('login') }}">Iniciar sesión</a>
    </main>
</body>
</html>
