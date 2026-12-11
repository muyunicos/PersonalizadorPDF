# Design

## Context

La pestana Test envia WebP al proxy de WordPress; este espera la inferencia del servicio local antes de responder. El servicio usa `ThreadingHTTPServer` y un bloqueo GPU compartido. Ver [proposal.md](./proposal.md) para la motivacion y [spec.md](./specs/procesamiento-ia-admin/spec.md) para el contrato observable.

## Goals / Non-Goals

**Goals:**
- Separar la aceptacion y el seguimiento de la inferencia para que las solicitudes de WordPress sean breves.
- Mantener una sola ejecucion GPU, orden FIFO y cancelacion observable sin finalizar abruptamente el proceso principal del servicio.
- Conservar el token unicamente en el trayecto servidor a servidor.

**Non-Goals:**
- Hacer persistente la cola o los resultados ante reinicios del servicio local.
- Cambiar los modelos IA, los formatos de entrada existentes ni el flujo del comprador.
- Desplegar el cambio o modificar configuracion de servicios externos.

## Decisions

### Contrato HTTP de trabajos

- `POST /jobs` recibe el WebP y la operacion/configuracion; valida entrada y devuelve `202` con `job_id` sin ejecutar la inferencia en el hilo HTTP.
- `GET /jobs/{job_id}` devuelve estado, fase, tiempo transcurrido, posicion si espera y estimacion si existe historial comparable.
- `POST /jobs/{job_id}/cancel` solicita cancelacion. `GET /jobs/{job_id}/result` entrega el WebP solo cuando el trabajo termino correctamente.
- El servicio protege estas rutas con el token ya usado por el tunel. WordPress agrega acciones AJAX con nonce y `manage_options`, y es el unico componente que llama al servicio. El navegador recibe el `job_id`, nunca el token.
- El resultado se descarga por separado del estado para evitar incluir bytes de imagen en cada consulta de polling. WordPress valida MIME/formato, tamano y dimensiones antes de responder con la estructura que ya consume la UI.

Se eligen recursos de trabajo explicitos en lugar de mantener la solicitud de inicio abierta o devolver una respuesta larga con polling dentro de PHP: cada peticion corta puede reintentarse y la cola sigue disponible aunque no haya una peticion de inferencia esperando.

### Cola y ciclo de vida

- Un worker del servicio toma la cola FIFO, con cinco trabajos esperando como maximo y uno activo. El worker comparte `bloqueo_gpu` con las rutas sincronicas existentes.
- Los trabajos se mantienen en memoria; los temporales que use un motor siguen limitados a su carpeta temporal y se limpian al salir del procesamiento. Un reinicio deja los identificadores antiguos como no disponibles y no recupera resultados parciales.
- Cancelar un trabajo en espera lo elimina inmediatamente. Para el activo se usa una senal cooperativa y se descarta cualquier salida si la cancelacion fue solicitada; el worker no libera la GPU ni inicia el siguiente trabajo hasta que el motor alcance un punto seguro y retorne.
- El polling de estado renueva el heartbeat. La UI solicita cancelacion al salir y el servicio marca para cancelar un trabajo cuyo heartbeat vence, como respaldo a eventos de navegador no confiables.

Se prefiere cancelacion cooperativa a terminar procesos de forma forzada: algunos adaptadores lanzan procesos hijos o runtimes compartidos, y matarlos podria dejar procesos huérfanos o un servicio inconsistente. En adaptadores sin interrupcion interna, la salida se descarta al volver la llamada de inferencia.

### Estimaciones y privacidad

- El servicio registra una muestra por trabajo exitoso: operacion, motor/modelo, dimensiones de entrada y salida, transparencia alfa ponderada y duracion total. Para un perfil exacto usa la mediana; si no existe, selecciona la muestra mas cercana del mismo motor/modelo, priorizando dimensiones y usando alfa como desempate.
- El historial anterior por operacion/modelo/rango de pixeles se conserva como respaldo aproximado mientras ese motor/modelo no tenga muestras nuevas.
- Sin muestras comparables solo se muestran fase y tiempo transcurrido. El progreso estimado se limita por debajo de 100%; la interfaz solo completa al recibir y validar el WebP.
- El historial no guarda bytes de imagenes ni tokens; solo conserva los metadatos de estimacion descritos arriba. Los trabajos y resultados en memoria expiran tras un periodo acotado y no se persisten.

Se elige historial local en el servicio frente a guardarlo en WordPress para que las estimaciones sigan disponibles aunque el proxy reinicie, sin transferir ni almacenar imagenes.

## Risks / Trade-offs

- [Un motor no expone puntos internos de cancelacion] -> La solicitud queda como cancelando y el resultado se descarta al retornar; la cola continua despues de liberar la GPU.
- [El servicio se reinicia durante una inferencia] -> Los trabajos en memoria desaparecen; WordPress informa identificador no disponible y el usuario puede iniciar otro trabajo.
- [Un motor nuevo no tiene historial compatible] -> Se omite ETA hasta reunir una muestra para ese motor; para dimensiones nuevas se estima con la muestra mas cercana del mismo motor y se etiqueta como aproximado.
- [Varias imagenes grandes esperan en memoria] -> Se conserva el limite actual de entrada por trabajo y se limita la cola a cinco; no se escriben archivos de imagen en el historial.
- [La pestaña se cierra sin ejecutar `pagehide`] -> La expiracion del heartbeat cancela el trabajo abandonado.

## Migration Plan

1. Implementar primero el contrato de trabajos en el servicio local, manteniendo las rutas sincronicas actuales.
2. Agregar el proxy WordPress y despues cambiar la pestana Test a inicio, polling y resultado.
3. Validar contratos y recorridos en pruebas locales antes de cualquier despliegue. El rollback consiste en volver la UI al proxy sincronico anterior; las rutas existentes permanecen disponibles.

## Open Questions

Ninguna que cambie el contrato acordado.
