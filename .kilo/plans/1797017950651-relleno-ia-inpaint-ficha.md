# Plan — Botón "Relleno IA" (inpainting MAT) en la ficha del comprador

## Contexto

Hoy el inpainting (`rellenar_huecos`, motor `lama|mat|...`) es **100% admin** (pestaña Test):
- `admin/test.php` + `assets/admin.js` (`#ec-inpainting`, `ejecutarTrabajoIA`, `inpaintingTieneHuecos`).
- Túnel PC→WP→navegador: `handle_ia_trabajo_inicio/estado/cancelar/resultado` en `personalizador-pdf.php`,
  protegidos por `seguridad()` que **exige `manage_options`** (línea 7102).
- El selector del comprador (`assets/selector-pmu.js`) ya compone un lienzo WebP **transparente** y
  resuelve el fondo con `resolverFondo()` (fila Fondo: color + damero + `auto`, ~línea 788-796).

Objetivo: dar al **comprador** un botón **"Relleno IA"** al lado de "auto" que, cuando el fondo auto es
transparente (no color fijo) y hay huecos reales, envíe el lienzo a la PC (MAT) y reemplace la foto del
campo por el WebP **opaco** resultante.

## Decisiones cerradas (con el usuario)

1. **Disponibilidad primero**: se consulta el servicio; si no responde (o falta token), el botón **no se
   muestra**. Nunca bloquea la compra (degradación estilo D5).
2. **Opt-in por campo/PDF** (flag en config) **+** disponibilidad. No es global.
3. **Motor fijo MAT** para el comprador; el default (`mat`) es configurable en la config del campo, pero
   la ficha **no** muestra selector de motor.
4. **Solo rellena huecos**: se usa con `encajar`/escala que dejan transparencia; no reemplaza foto entera.
   Trigger = fondo auto resuelto `transparent` **y** ≥1 píxel con alfa < 255 en el lienzo compuesto.

## Alcance

- **Sí**: endpoint comprador (nonce propio, sin `manage_options`), chequeo de disponibilidad cacheado,
  botón en `selector-pmu.js`, publicación de flags en `panel_ficha`/`campos_panel`, persistencia del
  resultado IA como foto del campo, tests.
- **No**: selector de motor en ficha, rate-limit duro por IP (el opt-in acota; se acota concurrencia por
  sesión), cambios en el motor PHP de PDF, cambios en TextMuy, API 010.

## Modelo de datos (clave)

La salida IA **no es reproducible por receta** (rompe "composición materializada bajo demanda", spec 035 D9)
y puede medir hasta 3000 px (el tope `original` de 2000 px la degradaría). Por eso:
- Nueva fila de foto con `origen: 'ia'` en `manifest.subidas[]`: `id` (sha12 de los bytes), `params` v2
  (`{gid,w,h,modo,escala,ox,oy,fondo,motor:'mat'}`), `sha`, `bytes`, `file` = `img/foto-{pdf}-{gid}-{receta}.webp`
  (determinista) **materializada de inmediato** con los bytes recibidos (no se recomponen).
- El `Compositor`/Motor la usa **directamente** (1:1, opaca) sin recomputar.
- Dedupe por `sha` de bytes (una foto IA = un `id`). Se persiste el WebP tal cual (sin recodificar).

Alternativa descartada: `origen:'original'` (cae al cap 2000 px y pierde tamaño).

## Seguridad y endpoints (comprador)

Reutilizar la lógica del túnel sin debilitar `seguridad()` (admin sigue igual). Extraer un helper privado
`nucleo_trabajo_ia_pc($entrada, $contexto)` desde los handlers actuales y crear handlers compradores
paralelos con **nonce de comprador** (estilo `handle_vista_previa`, `wp_verify_nonce` sin capability):
- `admin_post_pmu_ia_estado` → `handle_ia_estado_comprador` (disponibilidad).
- `admin_post_pmu_ia_inicio` / `_estado` / `_cancelar` / `_resultado` → variantes comprador.
- Nonce nuevo `pmu_ia` publicado en el puente de la ficha (`PMU_FICHA` / `panel_ficha_html`), junto a los nonces existentes.
- Contexto de job: reusar `clave_trabajo_ia_pc($userId,$jobId)` (sirve para invitado `0` y cliente).
- SSRF: reusar `base_tunel_ia()` (allowlist `ai.loc.ar` / `*.trycloudflare.com`, solo HTTPS).

## Chequeo de disponibilidad

- `handle_ia_estado_comprador`: si `ia_config()['token']===''` → no disponible. Si no, `wp_remote_get(base.'/health')`
  (timeout ~5 s, `redirection 0`) y cachear el veredicto ~30-60 s en transient keyed por `base`.
- La ficha lo consulta al montar el cargador (una vez) y decide mostrar/ocultar el botón.

## UI/UX (selector-pmu.js)

- En la fila Fondo (~793), tras `spmu-fondo-auto`, añadir `<button class="button spmu-fondo-ia" hidden>Relleno IA</button>`.
- Mostrarlo solo si: `config.rellenoIa` (opt-in del campo) **y** disponibilidad OK **y** el lienzo actual
  tiene huecos (reusar `inpaintingTieneHuecos` sobre el blob compuesto) **y** `resolverFondo(...)` auto === 'transparent'.
- Al pulsar: deshabilitar controles, construir `FormData` con `pipeline = {modo:'manual', tareas:[{tipo:'rellenar_huecos', motor: config.iaMotor||'mat'}]}`
  + `imagen` = blob WebP del lienzo; correr el flujo comprador (inicio→poll→resultado) con `pmu_ia` nonce.
- Recibir WebP opaco: validar opacidad (reusar la verificación del admin), crear blob, cargarlo como nueva
  foto del campo (mismo camino que el recorte del selector: `onRecorte`/`anotarRecorte` + subida), repintar preview.
- Fallo (PC caída a mitad, job `failed`, timeout): aviso inline accionable, **no** bloquea; queda la foto previa.

## Config (opt-in)

- Campo (`datos.json`): `relleno_ia: true|false` (default false) e `ia_motor` (default `'mat'`).
- `panel_ficha()` (~888) publica por campo: `relleno_ia`, `ia_motor` (junto a `grupo_w/h`, `envoltura`, `transp`).
- `PURO.normalizarRanura` (tienda.js ~41) y `CargadorPMU.normalizarRanuras` (cargador-pmu.js) **deben** propagar
  `rellenoIa`/`iaMotor` (regla de los dos normalizadores, §5 AGENTS).
- `campos_panel` (~6963) y el editor de Campos (`admin/campos.php`) exponen el toggle.

## Tareas ordenadas

1. Extraer `nucleo_trabajo_ia_pc()` y refactorizar los 4 handlers admin para que deleguen (sin cambio de
   comportamiento). `php -l` + `php tests/texto_puente.php pipeline_pc*` / `ia_config*`.
2. Añadir handlers compradores `pmu_ia_*` (nonce `pmu_ia`, sin `manage_options`) que reusan el núcleo.
   `php -l` + fase nueva en `texto_puente.php`.
3. `handle_ia_estado_comprador` (health + transient). `php -l`.
4. Publicar flags en `panel_ficha`/`campos_panel`/`panel_ficha_html` + nonce `pmu_ia` en el puente.
5. Modelo de datos `origen:'ia'`: `registrar_fotos`/pool + `Compositor`/Motor (usar bytes directos, sin recomponer).
   `php tests/compositor.php` + `php tests/motor_smoke.php`.
6. UI `selector-pmu.js`: botón + trigger + flujo + opacidad + fallbacks. `node tests/selector-contrato.test.js`,
   `node tests/conducta-selector.test.js`.
7. Config editor `admin/campos.php` (toggle `relleno_ia`, default motor). `php tests/campos_migracion.php`.
8. Tests nuevos: `node tests/relleno-ia-contrato.test.js` (wiring del botón/trigger/endpoint) y fase PHP
   `texto_puente.php relleno_ia` (nonce comprador, disponibilidad, persistencia `origen:'ia'`).

## Validación

- PHP: `php -l` en cada archivo tocado; `php tests/motor_smoke.php`, `php tests/compositor.php`,
  `php tests/campos_migracion.php`, `php tests/texto_puente.php <fases>`.
- Node: `node tests/selector-contrato.test.js`, `node tests/conducta-selector.test.js`,
  `node tests/cargador-recetas.test.js`, `node tests/vistas-contrato.test.js`, nuevo `relleno-ia-contrato.test.js`.
- E2E lab (manual/Playwright): con PC online, campo opt-in → aparece "Relleno IA" tras dejar huecos en
  `encajar`; genera WebP opaco y lo sube; con PC offline el botón no aparece y la compra no se bloquea.

## Riesgos

- **Dependencia de la PC** para el comprador (cruza la frontera "no participa del flujo del comprador" de
  AGENTS.md §1). Mitigado por opt-in + availability-gate + degradación.
- **Abuso/costo**: jobs IA disparables por el comprador. Mitigado por opt-in por campo/PDF y concurrencia
  acotada por sesión (máx. 1 job IA activo por sesión).
- **No determinismo**: la fila `origen:'ia'` debe persistir bytes (no recomponer); documentado arriba.
- **Tamaño > 2000 px**: por eso `origen:'ia'` y no `original`.

## Preguntas abiertas

- Ninguna bloqueante. Fuera de alcance: rate-limit por IP, selector de motor en ficha, API 010.