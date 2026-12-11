# MediFlow académico

Versión de evaluación de un sistema de gestión clínica. Usa Laravel 13, Blade, Alpine.js y SQLite. Los ejercicios, las pruebas y las capturas deben usar exclusivamente datos ficticios.

## Qué se puede revisar

- **Identidad y acceso.** Inicio de sesión, verificación de correo, recuperación de contraseña, MFA, invitaciones, roles y permisos por clínica y sucursal.
- **Operación clínica.** Pacientes, médicos, horarios, agenda, citas, consultas, historiales y recetas.
- **Administración.** Servicios, usuarios, ajustes de clínica y auditoría.
- **Finanzas.** Registro de pagos de pacientes, transacciones, recibos, reportes y estadísticas. El registro de pagos es local.
- **Implementación.** Modelos Eloquent, migraciones, controladores, validación de solicitudes, servicios, vistas Blade y pruebas de módulos.

La copia omite la página comercial, la captación de prospectos, el asistente automatizado, la administración global de suscripciones, las configuraciones de infraestructura, el despliegue y los recursos gráficos originales. El correo se captura en memoria y las integraciones externas quedan fuera del ejercicio. Las dependencias de terceros conservan sus propios términos. El código de la aplicación se prepara para evaluación académica.

## Puesta en marcha local

Utiliza un directorio nuevo para la práctica. Se requiere PHP 8.4 con Composer 2, SQLite mediante PDO, y las extensiones PHP cURL, DOM/XML, Fileinfo, GD, Mbstring y ZIP. Para el frontend se recomienda Node.js 22.12 o posterior dentro de la rama 22, o Node.js 24.

Desde la raíz, crea la configuración local y una base SQLite dedicada a la práctica.

```bash
composer install --no-interaction
npm ci --ignore-scripts
npm run build
if [ ! -f .env ]; then
    cp .env.example .env
    php artisan key:generate
fi
test -f database/database.sqlite || touch database/database.sqlite
php artisan migrate --seed
```

Ejecuta `key:generate` al crear la configuración por primera vez. Conserva esa clave entre sesiones para que Laravel pueda descifrar los secretos MFA que guarda localmente. Usa la configuración de ejemplo con base SQLite y correo `array`. Guarda `.env`, la base SQLite y sus datos solo en tu equipo.

En Bash, elige una contraseña exclusiva para la práctica de al menos 16 caracteres y carga los registros de demostración.

```bash
read -r -s -p 'Contraseña local de práctica: ' demo_password
printf '\n'
ACADEMIC_DEMO_PASSWORD="$demo_password" php artisan db:seed --class=AcademicDemoSeeder
unset demo_password
php artisan serve --host=127.0.0.1 --port=8010
```

Usa `http://127.0.0.1:8010` y la cuenta ficticia `evaluador@example.test`. Completa la configuración de MFA cuando la aplicación la solicite y conserva localmente los códigos de recuperación. El seeder crea una clínica, una sucursal, un profesional, un servicio y un paciente de práctica. Si vuelves a ejecutarlo, se conserva la contraseña de la cuenta existente. Para probar la agenda, configura el horario del profesional antes de crear una cita.

## Pruebas

```bash
php artisan route:list --except-vendor
php -d memory_limit=512M vendor/bin/phpunit
npm test
```

Las pruebas PHP usan SQLite en memoria y correo en memoria. Las pruebas JavaScript cubren el manejo de almacenamiento del navegador. Esta edición se orienta a SQLite local. MySQL, SMTP, pasarelas externas, pruebas de navegador completas e infraestructura remota quedan fuera de la validación de esta edición.

## Dónde leer el código

| Ruta | Contenido |
| --- | --- |
| `app/Models/` y `database/` | Entidades, relaciones, migraciones, fábricas y datos de práctica |
| `routes/`, `app/Http/` y `app/Services/` | Entradas HTTP, permisos, validación y lógica de aplicación |
| `resources/` y `public/` | Vistas, estilos, scripts y recurso visual académico |
| `tests/` | Pruebas de módulos y de utilidades del navegador |
