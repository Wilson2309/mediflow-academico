@include('errors.layout', [
    'statusCode' => 500,
    'eyebrow' => 'Problema temporal',
    'title' => "No pudimos completar la solicitud.",
    'message' => "Se produjo un problema interno. Int\u{00E9}ntalo nuevamente m\u{00E1}s tarde.",
])
