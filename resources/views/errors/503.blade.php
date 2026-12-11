@include('errors.layout', [
    'statusCode' => 503,
    'eyebrow' => 'Servicio temporalmente no disponible',
    'title' => "MediFlow no est\u{00E1} disponible temporalmente.",
    'message' => "Estamos realizando tareas de mantenimiento o el servicio est\u{00E1} temporalmente ocupado.",
])
