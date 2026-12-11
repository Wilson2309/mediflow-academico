@include('errors.layout', [
    'statusCode' => 404,
    'eyebrow' => 'Contenido no encontrado',
    'title' => "No encontramos esta p\u{00E1}gina.",
    'message' => "Es posible que el enlace haya cambiado o ya no exista.",
])
