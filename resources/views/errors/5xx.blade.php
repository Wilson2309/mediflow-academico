@include('errors.layout', [
    'statusCode' => $exception->getStatusCode(),
    'eyebrow' => 'Problema temporal',
    'title' => "No pudimos completar la solicitud.",
    'message' => "El servicio encontr\u{00F3} un problema interno. Int\u{00E9}ntalo nuevamente m\u{00E1}s tarde.",
])
