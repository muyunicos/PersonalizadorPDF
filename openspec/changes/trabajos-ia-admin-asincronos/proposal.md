# Proposal

## Why

Las pruebas de imagen de la pestana Test mantienen abierta una solicitud de WordPress mientras la PC ejecuta modelos de IA lentos; el proxy puede agotar el tiempo de Hostinger antes de recibir la respuesta. Separar la aceptacion del trabajo de su procesamiento permite consultar estado mediante solicitudes breves y evita que las inferencias largas dependan de una conexion HTTP abierta.

## What Changes

- Agregar un contrato de trabajos asincronos para las operaciones de imagen que la pestana Test envia al servicio IA local.
- Serializar los trabajos en una cola FIFO con un unico worker y un maximo de cinco trabajos en espera.
- Incorporar consulta de estado, posicion, estimaciones aproximadas, cancelacion y deteccion de sesiones de navegador desaparecidas.
- Mantener WordPress como proxy autenticado: el token del servicio no se expone al navegador y los resultados WebP se validan antes de entregarse.
- Actualizar la pestana Test y sus pruebas para el nuevo ciclo de vida, conservando `/health` y `/preferencias` sincronicos.

## Capabilities

### New Capabilities
- `procesamiento-ia-admin`: Trabajos asincronos de imagen para las pruebas administrativas, cola serial, seguimiento, estimaciones, cancelacion y proxy autenticado.

### Modified Capabilities

## Impact

- Plugin WordPress: `personalizador-pdf.php`, `assets/admin.js`, `admin/test.php` y pruebas PHP/JS.
- Servicio IA local: `salud.py`, adaptadores de inpainting, `test_pipeline.py` y `LEEME.md`.
- Transporte tunelado: conserva WebP estricto y el token servidor a servidor.
- No incluye el flujo de compra, la API de procesamiento de pedidos ni despliegue a produccion.
