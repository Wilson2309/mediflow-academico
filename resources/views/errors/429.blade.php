@include('errors.layout', [
    'statusCode' => 429,
    'eyebrow' => 'Protecci\u{00F3}n de acceso',
    'title' => 'Demasiados intentos.',
    'message' => "Espera un momento antes de volver a intentarlo.",
])
