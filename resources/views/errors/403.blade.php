@include('errors.layout', [
    'statusCode' => 403,
    'eyebrow' => 'Acceso protegido',
    'title' => "No tienes permiso para acceder a esta secci\u{00F3}n.",
    'message' => "Tu cuenta no tiene autorizaci\u{00F3}n para realizar esta acci\u{00F3}n.",
])
