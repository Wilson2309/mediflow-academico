@include('errors.layout', [
    'statusCode' => $exception->getStatusCode(),
    'eyebrow' => 'Solicitud no disponible',
    'title' => "No pudimos abrir esta secci\u{00F3}n.",
    'message' => "Revisa el enlace o vuelve al inicio para continuar de forma segura.",
])
