# Tasks

## 1. Servicio IA local

- [x] 1.1 Implementar `POST /jobs`, estado y resultado con cola FIFO de un worker y cinco lugares de espera; verificar aceptacion, orden, cola llena, respuestas JSON y reinicio en `test_pipeline.py`.
- [x] 1.2 Implementar cancelacion de trabajos en espera/activos, lease por heartbeat y limpieza de resultados; verificar que el trabajo cancelado no publica salida y que la cola continua en pruebas del servicio.
- [x] 1.3 Agregar estimaciones por historial agregado de operacion/modelo/tamano y documentar rutas, estados, errores y limites en `LEEME.md`; verificar que el historial no contiene bytes de imagen y que la estimacion sin muestras queda vacia.

## 2. Proxy seguro en WordPress

- [x] 2.1 Agregar acciones autenticadas para iniciar, consultar y cancelar trabajos; verificar nonce, capacidad, token solo servidor-servidor y manejo de errores en `tests/texto_puente.php`.
- [x] 2.2 Validar y devolver el resultado WebP solo tras estado completado; verificar formato, dimensiones, limites, error remoto y compatibilidad del payload en las fases del arnes PHP.

## 3. Consola Test

- [x] 3.1 Cambiar las operaciones de imagen a inicio/poll/resultado y mostrar fase, tiempo, posicion y estimacion aproximada; verificar primera ejecucion sin ETA, no llegar a 100% antes de validar y errores visibles.
- [x] 3.2 Agregar Cancelar, aviso al salir y cancelacion de mejor esfuerzo con heartbeat de respaldo; verificar cancelacion en cola/activa, cierre y limpieza con pruebas de comportamiento JS.

## 4. Verificacion integrada

- [x] 4.1 Ejecutar las suites dirigidas del servicio, PHP y JS y corregir regresiones del ciclo completo; verificar procesamiento exitoso, fallo, cola FIFO, cancelacion y limite de espera sin desplegar.

## Workflow follow-up

- Revisar y archivar el change cuando la implementacion local y las verificaciones esten completas.
- No publicar ni desplegar a produccion sin aprobacion explicita.
