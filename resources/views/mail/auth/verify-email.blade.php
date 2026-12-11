<x-mail::layout>
<x-slot:header>
<x-mail::header :url="config('app.url')">
<span style="color: #2563EB; font-size: 24px; font-weight: 800; letter-spacing: -0.025em;">MediFlow</span>
</x-mail::header>
</x-slot:header>

# Confirma tu direcci&oacute;n de correo

Hola, {{ $userName }}.

Tu cuenta de MediFlow est&aacute; casi lista. Confirma tu direcci&oacute;n de correo para continuar con la configuraci&oacute;n segura de tu acceso.

<x-mail::button :url="$verificationUrl" color="primary">
Verificar correo
</x-mail::button>

Por seguridad, este enlace tiene una vigencia limitada.

Si no esperabas este mensaje, puedes ignorarlo.

<x-slot:subcopy>
Este mensaje fue enviado para proteger el acceso a tu cuenta. MediFlow nunca te pedir&aacute; tu contrase&ntilde;a, secreto MFA ni c&oacute;digos de recuperaci&oacute;n por correo.
</x-slot:subcopy>

<x-slot:footer>
<x-mail::footer>
MediFlow &middot; Gesti&oacute;n cl&iacute;nica segura
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
