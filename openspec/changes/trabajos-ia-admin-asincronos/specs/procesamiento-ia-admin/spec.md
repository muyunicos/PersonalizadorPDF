# Spec Delta

## Purpose

Permite ejecutar trabajos de imagen de la pestana Test mediante el servicio IA local sin mantener abierta una solicitud de WordPress durante la inferencia. Define el contrato observable de cola, seguimiento, cancelacion y proteccion de credenciales.

## ADDED Requirements

### Requirement: Aceptacion asincrona de trabajos de imagen
El sistema SHALL aceptar las operaciones de imagen integradas de la pestana Test y devolver un identificador de trabajo antes de esperar a que termine la inferencia.

#### Scenario: Trabajo aceptado
- **WHEN** un administrador autorizado envia una imagen y una operacion valida
- **THEN** WordPress devuelve un identificador y un estado inicial sin esperar el resultado de IA

#### Scenario: Cola llena
- **WHEN** ya hay cinco trabajos esperando ademas del trabajo activo
- **THEN** el sistema rechaza el nuevo trabajo con un error claro y no lo agrega a la cola

### Requirement: Procesamiento serial FIFO
El servicio SHALL ejecutar como maximo un trabajo de imagen a la vez y SHALL iniciar los trabajos aceptados en orden de llegada.

#### Scenario: Trabajos concurrentes
- **WHEN** llegan varios trabajos mientras otro esta activo
- **THEN** se procesan uno por uno, en orden FIFO, sin inferencias simultaneas

#### Scenario: Trabajo en espera cancelado
- **WHEN** se cancela un trabajo que aun espera
- **THEN** se quita de la cola y los demas conservan su orden

### Requirement: Consulta de estado y estimaciones
El sistema SHALL permitir consultar el estado por identificador e informar fase, tiempo transcurrido y posicion de cola cuando correspondan; las estimaciones se identifican como aproximadas.

#### Scenario: Trabajo en espera
- **WHEN** se consulta un trabajo que no comenzo
- **THEN** se informa que espera y su posicion en la cola

#### Scenario: Sin historial de duracion
- **WHEN** no hay datos previos comparables para estimar la operacion, el modelo y el tamano
- **THEN** se informa la fase y el tiempo transcurrido sin inventar porcentaje ni tiempo restante

#### Scenario: Resultado validado
- **WHEN** el trabajo sigue procesandose o su WebP aun no fue validado
- **THEN** la interfaz no lo presenta como 100 por ciento completado

### Requirement: Cancelacion segura y continuidad de cola
El sistema SHALL cancelar de inmediato un trabajo en espera y SHALL descartar el resultado de un trabajo activo cuando alcance un punto seguro de cancelacion.

#### Scenario: Cancelar trabajo activo
- **WHEN** se solicita cancelar el trabajo activo
- **THEN** no se entrega su resultado y el siguiente trabajo comienza cuando se libera el procesamiento

#### Scenario: Pagina cerrada o recargada
- **WHEN** el navegador deja de enviar el heartbeat del trabajo
- **THEN** el sistema solicita su cancelacion y evita publicar un resultado abandonado

### Requirement: Proxy autenticado y resultado WebP
WordPress SHALL autenticar cada accion de inicio, estado y cancelacion, conservar el token fuera del navegador y validar el resultado WebP antes de entregarlo a la interfaz.

#### Scenario: Sesion no autorizada
- **WHEN** una solicitud carece de nonce valido o capacidad administrativa
- **THEN** WordPress la rechaza sin consultar ni modificar el servicio IA

#### Scenario: Resultado de imagen invalido
- **WHEN** el servicio devuelve una salida que no es WebP valida o excede los limites admitidos
- **THEN** WordPress informa el fallo y no entrega la imagen como resultado exitoso

#### Scenario: Consulta al servicio local
- **WHEN** WordPress inicia, consulta o cancela un trabajo
- **THEN** el token se envia solo en la comunicacion servidor a servidor y nunca en la respuesta al navegador

### Requirement: Historial de duraciones sin imagenes
El sistema SHALL conservar solo muestras agregadas de duracion por operacion, modelo y rango de tamano para estimaciones, sin guardar imagenes de entrada o salida en ese historial.

#### Scenario: Trabajo completado
- **WHEN** termina correctamente un trabajo
- **THEN** se registra su duracion agregada para futuras estimaciones sin almacenar sus bytes de imagen
