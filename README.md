# Laravel PagosYa

Paquete independiente para integrar cobros QR de PagosYa en proyectos Laravel. No incorpora tablas, modelos, rutas ni controladores obligatorios. Conserva los nombres de campos de la API y devuelve arrays asociativos.

Versión: 0.1.1 (desarrollo). Nombre Composer: `drokan02/laravel-pagosya`. Namespace: `Drokan\PagosYa`.

## Requisitos

- PHP 8.2 o superior (dentro de la serie 8.x).
- Laravel 11, 12 o 13, sujeto a los requisitos PHP de cada versión. Los rangos Composer son propuestos; la integración con cada versión aún requiere validación.
- Composer y un proyecto Laravel existente.
- Una credencial de PagosYa del ambiente correspondiente.

## Instalación local

Descomprime este ZIP de modo que `laravel-pagosya` sea una carpeta hermana de tu proyecto Laravel. Desde la raíz de tu proyecto Laravel (donde está `artisan`):

```powershell
composer config repositories.pagosya path ../laravel-pagosya
composer require "drokan02/laravel-pagosya:@dev"
```

El ServiceProvider y la fachada se registran por descubrimiento de paquetes. Si el proyecto desactiva auto-discovery, registra `Drokan\PagosYa\PagosYaServiceProvider::class` manualmente (en `bootstrap/providers.php` de Laravel 11+).

### Publicación automática de configuración

Al finalizar correctamente `php artisan package:discover`, el ServiceProvider publica `config/pagosya.php` si todavía no existe. Laravel ejecuta normalmente ese comando mediante sus scripts de Composer al instalar o actualizar dependencias. No se modifica el `composer.json` de la aplicación ni se sobrescribe una configuración existente. Tampoco se crea o modifica el `.env` automáticamente.

Si se ejecutó Composer con `--no-scripts`, el descubrimiento está desactivado, el entorno no emite el evento de consola o no hay permisos de escritura, la publicación automática puede no ocurrir. Después de habilitar el descubrimiento (o registrar manualmente el proveedor) y corregir permisos, utiliza:

```powershell
php artisan package:discover
```

También sigue disponible la publicación manual:

```powershell
php artisan vendor:publish --tag=pagosya-config
```

La configuración predeterminada sigue cargándose mediante `mergeConfigFrom` aunque no se haya publicado el archivo. Si necesitas aplicar cambios del archivo de configuración de una versión anterior, intégralos manualmente; no se usa `--force`.

No es necesario publicar el paquete en Packagist para probarlo localmente. El nombre de Composer es una propuesta; no se afirma que exista un repositorio remoto publicado.

## Configuración

Agrega al `.env` del proyecto que consume el paquete (no al repositorio del paquete):

```dotenv
PAGOSYA_ENVIRONMENT=sandbox
PAGOSYA_API_KEY=
PAGOSYA_WEBHOOK_SECRET=
PAGOSYA_BILLING_TOKEN=
PAGOSYA_SUCCESS_URL=https://example.test/pago/exitoso
PAGOSYA_CANCEL_URL=https://example.test/pago/cancelado
```

Reemplaza `PAGOSYA_API_KEY` por tu clave `sk_test_...` obtenida de PagosYa. Las dos URLs son de ejemplo: reemplázalas por las correspondientes a tu aplicación (o indica ambas URLs en cada solicitud). El regreso a esas URLs no confirma un pago. Para el comando Sandbox, si no configuras URLs se usan rutas de prueba derivadas de APP_URL.

```powershell
php artisan config:clear
```

El archivo publicado `config/pagosya.php` permite configurar ambiente, credenciales, URLs, vigencia, tiempo de espera y branding de prueba. No almacenes claves en código, frontend, repositorios, capturas ni logs. Si una clave quedó expuesta, pide que sea revocada y reemplazada. El host de la API es configuración de confianza, nunca debe proceder de datos de usuarios.

## Prueba real del paquete en Sandbox

Desde el proyecto Laravel:

```powershell
php artisan pagosya:sandbox --amount=10
php artisan pagosya:sandbox --amount=25 --white-label
```

Cada comando crea una referencia única y escribe un archivo PNG en `storage/app/pagosya/`. Imprime la ruta, el identificador y el estado; no imprime la clave ni el Base64. En PowerShell puedes abrir el último archivo así:

```powershell
Get-ChildItem .\storage\app\pagosya\*.png | Sort-Object LastWriteTime -Descending | Select-Object -First 1 | Invoke-Item
```

La prueba es estrictamente Sandbox: el comando rechaza producción y comprueba `environment=sandbox` y `livemode=false` antes de guardar la imagen. El QR no es pagable, no genera comisiones ni webhooks. Si los comandos fallan, revisa la configuración, conectividad y respuesta de error sin publicar claves.

## Uso desde Laravel

```php
use Drokan\PagosYa\Facades\PagosYa;

$payment = PagosYa::create([
    'amount' => 150.00,
    'currency' => 'BOB',
    'order_id' => 'VENTA-001',
    'expiration_minutes' => 5,
]);

$checkoutId = $payment['checkout_id'] ?? $payment['id'];
$qr = $payment['qr']['data_url'] ?? $payment['qr_image'] ?? null;
```

Para una venta real, toma el monto de una orden persistida en tu backend y usa una referencia única de intento. No aceptes el monto, la referencia de otra venta ni la URL de consulta directamente del cliente. Conserva los identificadores y los datos devueltos por la API, incluidos `status_url` y `expires_at` si existen. Envía al frontend únicamente los campos necesarios, por ejemplo la referencia, el importe y la imagen. No envíes las credenciales ni la respuesta completa si contiene información interna.

### Branding de prueba

```php
use Drokan\PagosYa\Enums\BrandingMode;
use Drokan\PagosYa\Facades\PagosYa;

$payment = PagosYa::create([
    'amount' => 25.00,
    'order_id' => 'TEST-WHITE-001',
    'branding_mode' => BrandingMode::WhiteLabel,
]);
```

Por defecto no se envía `branding_mode` (Embedded en Sandbox). En producción el tipo de QR lo determina la cuenta, no un parámetro. El cliente rechaza `branding_mode` en producción. Si configuras `branding_mode` globalmente para pruebas, elimínalo antes de cambiar de ambiente.

### Producción (pendiente de validación real)

Activa tu modalidad con PagosYa, configura una integración bancaria habilitada, registra el webhook HTTPS, y consigue la API Key de producción y el secreto independiente para verificar webhooks. Confirma antes los requisitos de persona natural sin NIT.

```dotenv
PAGOSYA_ENVIRONMENT=production
PAGOSYA_API_KEY=
PAGOSYA_WEBHOOK_SECRET=
PAGOSYA_BILLING_TOKEN=
```

La clave debe empezar con `pk_live_` según el PDF recibido. Consulta el estado mediante la URL `status_url` obtenida y guardada **por el backend**, nunca una URL suministrada por el usuario:

```php
$status = PagosYa::status($storedStatusUrl);
$isCompleted = PagosYa::isCompleted($status);
```

La URL debe usar HTTPS y coincidir con el origen y la ruta de funciones de la API configurada. Esta restricción defensiva puede necesitar ajustarse si la respuesta oficial de producción utiliza un origen diferente; verifica la URL con PagosYa antes de cambiarla. El transporte no sigue redirecciones HTTP. La consulta no está disponible en Sandbox.

`isCompleted()` únicamente comprueba que el valor del campo `status` sea `completed`; no valida por sí solo que corresponda a la venta correcta. Antes de marcar una venta pagada, compara identificador, referencia, monto y moneda con la orden local. Los otros estados (`pending`, `processing`, `expired`, `failed`, `cancelled`) no acreditan una venta.

### Webhook

El evento documentado es `checkout.completed`; la cabecera es `X-PagosYa-Signature`. La firma es HMAC-SHA256 hexadecimal sobre el cuerpo original. El secreto de webhook no es la API key de ventas.

Ejemplo parcial de la lógica que debe incorporarse a tu propio controlador (no es una ruta de acreditación completa):

```php
$valid = PagosYa::verifyWebhook(
    $request->getContent(),
    $request->header('X-PagosYa-Signature')
);

abort_unless($valid, 401);

// Analizar el evento; recuperar la orden local y consultar el estado oficial.
// Validar checkout, importe, moneda y referencia antes de actualizar la venta.
// Hacer la actualización dentro de una transacción e impedir duplicados.
```

Registra una ruta HTTPS de backend sin autenticación de usuario ni CSRF de formularios, pero siempre verifica la firma. La implementación del almacenamiento, la idempotencia y el esquema exacto de eventos se dejan al sistema consumidor. El PDF tiene los ejemplos de payload de webhook cerrados; no se inventa su estructura. El webhook real se prueba en producción con Bs 0,10 o Bs 1 y no se puede validar de extremo a extremo en Sandbox.

### Consultar comisiones (solo producción)

Requiere `PAGOSYA_BILLING_TOKEN`, una credencial independiente. Los montos que lleguen como strings decimales se devuelven sin convertirlos a float.

```php
$summary = PagosYa::billingSummary();
$invoices = PagosYa::invoices(limit: 50, offset: 0);
$invoice = PagosYa::invoice($invoiceId);
$ledger = PagosYa::ledger(limit: 50, offset: 0);
```

El PDF identifica `POST ?resource=qr` para solicitar el QR de una factura abierta, pero no deja visible su cuerpo exacto. Se omite ese método en esta versión; puedes liquidar comisiones mediante el dashboard oficial. No hay métodos de retiro o transferencia de fondos.

### Manejo de errores

```php
use Drokan\PagosYa\Exceptions\PagosYaException;

try {
    $payment = PagosYa::create($data);
} catch (PagosYaException $exception) {
    $status = $exception->httpStatus;
    $code = $exception->apiError;
    // Decide cómo gestionar el error sin exponer credenciales.
}
```

Los errores 409 (referencia repetida/conflicto), 429 (límite de solicitudes), 402 (facturación) y 503 (servicio no disponible) se distinguen. No hay reintentos automáticos de POST. Si el resultado de la creación es incierto, investiga el intento previo antes de crear otro QR. Respeta `Retry-After` y los límites del servicio. Un 503 `BILLING_STATUS_UNAVAILABLE` no demuestra una deuda vencida.

## Pruebas automatizadas del paquete

Desde la carpeta `laravel-pagosya`:

```powershell
php tests/run.php
php tests/config-publication.php
```

O, si tienes Composer:

```powershell
composer test
```

Las pruebas usan un transporte simulado y no envían peticiones externas. En el entorno de creación se ejecutaron 22 casos con PHP 8.4 y el analizador de sintaxis `php -l` para todos los archivos PHP. Consulta `TEST-RESULTS.txt`. No se pudo instalar ni arrancar Laravel en ese entorno porque Composer no está disponible. El comando Artisan de prueba se entrega para ejecutar el flujo real en tu proyecto local.

## Fuente y alcance

Implementado tomando como referencia el PDF «API de pagos QR en Bolivia para desarrolladores | PagosYa» (5/12/2026, páginas 5–7 y 10–17), y los dos checkouts Sandbox que el usuario ejecutó previamente desde PowerShell. El paquete es independiente y no es un SDK oficial de PagosYa. Los endpoints de producción, facturación y el webhook todavía no han sido comprobados con credenciales reales. Las condiciones de acceso sin NIT siguen pendientes de confirmación.

No se incluye una licencia abierta: el propietario del proyecto puede elegirla antes de publicar el código.
