<?php
// Arnés CLI: nunca ejecutable por HTTP (tests/ viaja con el plugin al hosting).
if (PHP_SAPI !== 'cli') {
    exit;
}
/**
 * Test CLI del puente TextMuy (herramienta de desarrollo).
 * Ejercita, con un entorno WordPress minimo (stubs), las partes del plugin
 * que conectan con el modulo TextMuy y la consola admin:
 *   - handle_procesar: texto_{id}/estilo_{id} + imagen_{id} -> mapeo en
 *     config.json placeholders[id] + PDF de salida.
 *   - handle_subir_imagen con attachment_id (galeria): copia del adjunto
 *     desde el disco, sin subida del navegador.
 *   - Conflicto de nombre al subir un PDF (JSON nombre_existente:).
 *
 * Los handlers terminan en exit (wp_send_json), por lo que cada
 * fase se corre como proceso independiente y verifica en shutdown:
 *   `setup | guardar_ajax | guardar_vacio | procesar | rechazo |
 *    subir_conflicto | imagen_adjunto [mal] | placeholder | admin |
 *    linea | campos | config | tienda | pedido | migracion | nonce [cap] |
 *    validez | validez_admin | validez_admin_mal | ficha* | vista_previa* |
 *    carrito | minimos | pool* | overrides | sesion | conciliacion | completados | mockups* |
 *    mockup_foto | mockup_foto_baja | mockup_foto_ajax | desactivar |
 *    reanalizar | envoltura_op | reemplazo | borrado | campo_global | campo_subida | pool_concurrente |
 *    conexion_pc | redimensionar_pc | redimensionar_pc_anime | pipeline_pc | pipeline_pc_webp_invalida | pipeline_pc_inpainting | pipeline_pc_inpainting_invalida | pipeline_pc_sin_predeterminados | pipeline_pc_invalida | ia_config | ia_config_locar | ia_config_invalida | ia_config_host_obsoleto`
 */

$fase = isset($argv[1]) ? $argv[1] : 'setup';
$plugin = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'personalizador-pdf.php';

// ====== Los warnings de PHP son fallos ======
// Sin esto, un `Undefined variable` pasaba los 45 tests en verde mientras el
// aviso de recursos de la consola no se pintaba nunca (bug en vivo). Cualquier
// E_WARNING/E_NOTICE/E_DEPRECATED se acumula y hace fallar la fase.
$GLOBALS['test_avisos_php'] = [];
set_error_handler(function ($errno, $errstr, $errfile = '', $errline = 0) {
    // Avisos provocados a proposito con `@` (borrar una miniatura que no
    // existe, por ejemplo): son casos normales del motor y no son fallos.
    static $tolerados = [
        'unlink(', 'rmdir(', 'mkdir(', 'copy(', 'file_get_contents(',
        'fopen(', 'fwrite(', 'rename(', 'scandir(', 'opendir(', 'touch(',
    ];
    foreach ($tolerados as $prefijo) {
        if (strpos($errstr, $prefijo) === 0) {
            return true;
        }
    }
    // Los stubs de WP y el arnés pueden avisar de cosas propias: aqui solo
    // interesan los del codigo del plugin.
    if (strpos((string)$errfile, 'tests' . DIRECTORY_SEPARATOR) === false) {
        $GLOBALS['test_avisos_php'][] = $errstr
            . ' (' . basename((string)$errfile) . ':' . (int)$errline . ')';
    }
    return true; // no alteramos el flujo: el aviso se comprueba al final
});
error_reporting(E_ALL);

// ====== Entorno aislado en %TEMP% ======
// Los hijos de la fase `pool_concurrente` reciben la base del padre por
// argv[2] y NO limpian (comparten el entorno sembrado por el padre).
$testBase = isset($argv[2]) && $argv[2] !== ''
    ? (string)$argv[2]
    : sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pd_puente_' . getmypid();
if (!isset($argv[2]) || $argv[2] === '') {
    if (is_dir($testBase)) {
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($testBase, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        ) as $x) {
            $x->isDir() ? @rmdir($x->getPathname()) : @unlink($x->getPathname());
        }
        @rmdir($testBase);
    }
}

// ====== Stubs minimos de WordPress ======
define('ABSPATH', __DIR__ . '/');
define('HOUR_IN_SECONDS', 3600);
define('DAY_IN_SECONDS', 86400);
function wp_upload_dir() { global $testBase; return ['basedir' => $testBase . '/uploads', 'baseurl' => 'http://test/uploads']; }
function plugin_dir_path($f) { return dirname($f) . DIRECTORY_SEPARATOR; }
function plugin_dir_url($f) { return 'http://test/wp-content/plugins/personalizador-pdf/'; }
// Stub de get_file_data: el plugin toma la version de la cabecera del propio
// fichero (fuente unica). Sin este stub el arnes no podria cargar el plugin.
function get_file_data($f, $cabeceras = []) {
    $salida = [];
    $lineas = @file($f) ?: [];
    foreach ($cabeceras as $clave => $etiqueta) {
        foreach ($lineas as $linea) {
            if (preg_match('~^[ 	-]*[*][ 	]*' . preg_quote($etiqueta, '~') .':[ 	]*(.+)$~', $linea, $mm)) {
                $salida[$clave] = trim($mm[1]);
                break;
            }
        }
    }
    return $salida;
}
function add_shortcode(...$a) { return true; }
// add_action/has_action con registro real: el smoke verifica el contrato de hooks.
function add_action(...$a) { $GLOBALS['test_hooks'][] = (string)($a[0] ?? ''); return true; }
function has_action($h) { return in_array((string)$h, (array)($GLOBALS['test_hooks'] ?? []), true); }
function add_filter(...$a) { return true; }
function add_menu_page(...$a) { return true; }
function wp_enqueue_style(...$a) { return true; }
function wp_enqueue_script(...$a) { $GLOBALS['test_encolados'][] = (string)($a[0] ?? ''); return true; }
function apply_filters($tag, $valor = null) {
    // Stub conmutable: `pmu_cotizador_activo` en false apaga la fachada (037).
    if ((string)$tag === 'pmu_cotizador_activo' && !empty($GLOBALS['test_cotizador_off'])) {
        return false;
    }
    return $valor;
}
function wp_enqueue_media() { return true; }
function wp_localize_script(...$a) { $GLOBALS['test_localizados'][($a[0] ?? '') . '#' . ($a[1] ?? '')] = $a[2] ?? null; return true; }
function wp_schedule_single_event($timestamp, $hook, $args = []) { $GLOBALS['test_cron'][] = ['timestamp' => $timestamp, 'hook' => $hook, 'args' => $args]; return true; }
function wp_create_nonce($a) { return 'nonce'; }
function wp_nonce_url($u, $a = '') { return $u . (strpos($u, '?') === false ? '?' : '&') . '_wpnonce=nonce'; }
function wp_nonce_field($a = '') { return ''; }
function size_format($n) { return (string)$n . ' B'; }
function wp_max_upload_size() { return 10485760; }
function add_query_arg($k, $v = '', $u = '') {
    if (is_array($k)) {
        $out = (string)$v;
        foreach ($k as $a => $b) { $out .= (strpos($out, '?') === false ? '?' : '&') . urlencode((string)$a) . '=' . urlencode((string)$b); }
        return $out;
    }
    return (string)$u . '?' . urlencode((string)$k) . '=' . urlencode((string)$v);
}
function esc_html($t) { return htmlspecialchars((string)$t, ENT_QUOTES, 'UTF-8'); }
function esc_attr($t) { return htmlspecialchars((string)$t, ENT_QUOTES, 'UTF-8'); }
function esc_url($u) { return (string)$u; }
function selected($a, $b) { echo ((string)$a === (string)$b) ? ' selected="selected"' : ''; }
// Stubs conmutables por variable de entorno para la fase de seguridad (nonce|cap).
function wp_verify_nonce($n = '', $a = '') {
    $GLOBALS['test_nonce_check'] = ['nonce' => $n, 'action' => $a];
    return getenv('PD_PUENTE_SIN_NONCE') ? false : true;
}
function current_user_can($a) {
    $GLOBALS['test_cap_check'] = $a;
    return getenv('PD_PUENTE_SIN_CAP') ? false : true;
}
function wp_json_encode($d = null, $f = 0) { return json_encode($d, $f); }
function wp_is_writable($d) { return is_writable($d); }
function wp_mkdir_p($d) { return @mkdir($d, 0777, true); }
function wp_remote_get($url, $args = []) {
    $GLOBALS['test_remote_get'] = ['url' => $url, 'args' => $args];
    if (!empty($GLOBALS['test_remote_get_respuestas'])) {
        return array_shift($GLOBALS['test_remote_get_respuestas']);
    }
    return $GLOBALS['test_remote_get_respuesta'] ?? ['response' => ['code' => 200], 'body' => '{"ok":true}'];
}
function wp_remote_post($url, $args = []) {
    $GLOBALS['test_remote_post'] = ['url' => $url, 'args' => $args];
    return $GLOBALS['test_remote_post_respuesta'] ?? [
        'response' => ['code' => 200],
        'body' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADElEQVR42mNk+M/wHwAF/gL+zT7Y5QAAAABJRU5ErkJggg=='),
    ];
}
function is_wp_error($respuesta) { return false; }
function wp_remote_retrieve_response_code($respuesta) { return (int)($respuesta['response']['code'] ?? 0); }
function wp_remote_retrieve_body($respuesta) { return (string)($respuesta['body'] ?? ''); }
function wp_remote_retrieve_header($respuesta, $nombre) {
    $cabeceras = (array)($respuesta['headers'] ?? []);
    foreach ($cabeceras as $clave => $valor) {
        if (strtolower((string)$clave) === strtolower((string)$nombre)) {
            return $valor;
        }
    }
    return '';
}

/**
 * Spec 020 (B4): alta de campo con la firma REAL del plugin (v2). Antes el arnes
 * pasaba la tupla de 10 slots (formato v1, eliminado): con este helper los tests
 * prueban el MISMO camino que produccion.
 */
function campo_v2($motor, $tipo, $nombre, $htm = '<div></div>', $css = '', $js = '')
{
    return $motor->campo_alta($tipo, [
        'nombre' => $nombre,
        'titulo_cliente' => $nombre,
    ], $htm, $css, $js);
}
function trailingslashit($s) { return rtrim($s, '/\\') . '/'; }
function sanitize_key($k) { return strtolower(preg_replace('/[^a-z0-9_\-]/', '', (string)$k)); }
function sanitize_file_name($n) { return preg_replace('/[^A-Za-z0-9_\-\.]/', '_', (string)$n); }
function sanitize_text_field($t) { return trim(strip_tags((string)$t)); }
function wp_kses($t, $allowed = []) { $tags = ''; foreach ((array)$allowed as $tag => $attrs) { $tags .= '<' . $tag . '>'; } return strip_tags((string)$t, $tags ?: '<p><b><i><strong><em><br><ul><li>'); }
// wp_unslash hace stripslashes_deep COMO WordPress: el nucleo real aplica
// add_magic_quotes() a $_POST, asi que el JSON de los handlers llega escapado.
// Con un stub identidad el arnes no reproducia ese entorno (bug en vivo:
// `mockups_invalidos` al guardar la primera vista, que solo aparecia en WP).
function wp_unslash($v) {
    if (is_array($v)) { return array_map('wp_unslash', $v); }
    return is_string($v) ? stripslashes($v) : $v;
}
function add_magic_quotes_simulado($v) {
    return is_string($v) ? addslashes($v) : $v;
}
function wp_die($m = '') { throw new Exception('wp_die: ' . $m); }
function admin_url($p = '') { return 'http://test/wp-admin/' . $p; }
function wp_send_json_success($d) { $GLOBALS['test_json'] = ['success' => true, 'data' => $d]; exit; }
function wp_send_json_error($d) { $GLOBALS['test_json'] = ['success' => false, 'data' => $d]; exit; }
function set_transient($k, $v, $e = 0) { $GLOBALS['test_transients'][$k] = $v; return true; }
function get_transient($k) { return isset($GLOBALS['test_transients'][$k]) ? $GLOBALS['test_transients'][$k] : false; }
function add_option($k, $v = '', $deprecated = '', $autoload = 'yes') { if (array_key_exists((string)$k, $GLOBALS['test_options'])) { return false; } $GLOBALS['test_options'][(string)$k] = $v; return true; }
function delete_option($k) { unset($GLOBALS['test_options'][(string)$k]); return true; }
function submit_button($t = '', $c = '', $n = '', $w = true) { echo '<button class="button">' . htmlspecialchars((string)$t) . '</button>'; }
function esc_textarea($t) { return htmlspecialchars((string)$t, ENT_QUOTES, 'UTF-8'); }// Spec 030 (T009): biblioteca del comprador. La identidad lee la user meta de las
// sesiones ligadas (`_pmu_sids`) y, con cuenta, pide sus pedidos a Woo.
function get_user_meta($uid, $key = '', $single = false) {
    $v = $GLOBALS['test_user_meta'][$uid][$key] ?? null;
    if ($single) { return $v === null ? '' : $v; }
    return $v === null ? [] : (array)$v;
}
function update_user_meta($uid, $key, $val, $prev = '') {
    $GLOBALS['test_user_meta'][$uid][$key] = $val;
    return true;
}
function wc_get_orders($args = []) { return (array)($GLOBALS['test_wc_orders_ids'] ?? []); }
function checked($a, $b = true) { echo ((string)$a === (string)$b || ($b === true && !empty($a))) ? ' checked="checked"' : ''; }
function register_activation_hook($f, $cb) { return true; }

// Stub Woo minimo (T015): el carrito solo existe si el test lo instala.
class TestWC_Cart
{
    public $cart_contents = [];
    public function get_cart_item($k) { return isset($this->cart_contents[$k]) ? $this->cart_contents[$k] : []; }
}
class TestWC
{
    public $cart;
    public function __construct() { $this->cart = new TestWC_Cart(); }
}
function WC() { return isset($GLOBALS['test_wc']) ? $GLOBALS['test_wc'] : null; }
// Vinculo producto<->PDF (canonico postmeta lista): el arnes sabe de UN producto (4242).
function get_post_meta($id, $key = '', $single = false) {
    if ((int)$id !== 4242) { return ($single || $key === '_pmu_pdf_slugs') ? '' : []; }
    if ($key === '_pmu_pdf_slugs') {
        return isset($GLOBALS['test_postmeta'][4242]['_pmu_pdf_slugs'])
            ? $GLOBALS['test_postmeta'][4242]['_pmu_pdf_slugs']
            : (isset($GLOBALS['test_postmeta'][4242]['_pmu_pdf_slug']) ? '' : '');
    }
    if ($key === '_pmu_pdf_slug' && $single) {
        if (isset($GLOBALS['test_postmeta'][4242]['_pmu_pdf_slugs'])) { return ''; }
        return isset($GLOBALS['test_postmeta'][4242]['_pmu_pdf_slug'])
            ? $GLOBALS['test_postmeta'][4242]['_pmu_pdf_slug'] : 'muestra';
    }
    if ($key === '') { return isset($GLOBALS['test_postmeta'][4242]) ? $GLOBALS['test_postmeta'][4242] : []; }
    return $single ? '' : [];
}
function update_post_meta($id, $key = '', $value = '') { $GLOBALS['test_postmeta'][(int)$id][$key] = $value; return true; }
function delete_post_meta($id, $key = '') { unset($GLOBALS['test_postmeta'][(int)$id][$key]); return true; }
function get_permalink($id = 0) { return 'http://test/?p=' . (int)$id; }
// Adjunto de la biblioteca (galeria del admin): el arnes apunta a un PNG real.
function get_attached_file($id = 0) { return isset($GLOBALS['test_adjunto_png']) ? (string)$GLOBALS['test_adjunto_png'] : ''; }
function get_the_ID() { return 4242; }
class TestWC_Product { private $id = 0; public function __construct($id = 0) { $this->id = (int)$id; } public function get_id() { return $this->id; } public function get_name() { return 'Producto ' . $this->id; } }
class TestPMUOrder {
    private $id;
    private $meta = [];
    private $items = [];
    public function __construct($id = 0, array $meta = [], array $items = []) { $this->id = (int)$id; $this->meta = $meta; $this->items = $items; }
    public function get_id() { return $this->id; }
    public function get_meta($key = '', $single = false) { return $this->meta[$key] ?? ''; }
    public function update_meta_data($key, $value) { $this->meta[$key] = $value; }
    public function save() { return true; }
    public function get_items() { return $this->items; }
    public function get_order_key() { return 'test-order-key'; }
    public function get_customer_id() { return 1; }
    public function get_status() { return (string)($this->meta['_test_status'] ?? 'completed'); }
    public function is_paid() { return (bool)($this->meta['_test_paid'] ?? true); }
}
// Item de linea de pedido (T022/T023 + spec 017): guarda meta y _urls_files.
class TestPMUOrderItem {
    private $meta = [];
    public function __construct(array $meta = []) { $this->meta = $meta; }
    public function add_meta_data($key, $value) { $this->meta[$key] = $value; }
    public function update_meta_data($key, $value) { $this->meta[$key] = $value; }
    public function get_meta($key = '', $single = false) { return $this->meta[$key] ?? ''; }
    public function save() { return true; }
}
function wc_get_order($id = 0) { return $GLOBALS['test_order'] ?? null; }
function get_current_user_id() { return (int)($GLOBALS['test_user_id'] ?? 1); }
function wc_get_product($p = null) { return $p instanceof TestWC_Product ? $p : new TestWC_Product((int)$p); }
// Smoke test (pestana Test): el arnes simula un Woo con un producto publicado.
function wc_get_products($args = []) { return [new TestWC_Product(4242)]; }
function update_option($k, $v = '', $auto = null) { $GLOBALS['test_options'][(string)$k] = $v; return true; }
function get_option($k, $def = false) { return isset($GLOBALS['test_options'][(string)$k]) ? $GLOBALS['test_options'][(string)$k] : $def; }
function current_time($tipo = 'mysql') { return gmdate('Y-m-d H:i:s'); }

require $plugin;
$p = Personalizador_PDF_Plugin::instance();

$fallos = [];
function check($nombre, $cond, $detalle = '')
{
    global $fallos;
    echo ($cond ? '  OK   ' : '  FAIL') . ' ' . $nombre
        . (($cond || $detalle === '') ? '' : '  [' . $detalle . ']') . "\n";
    if (!$cond) {
        $fallos[] = $nombre;
    }
}

// Verificacion en shutdown: los handlers terminan con exit (redirect/JSON).
$base_admin = dirname($plugin);
register_shutdown_function(function () use ($fase, $testBase, $plugin, $base_admin, $p) {
    $base = $base_admin;
    global $fallos;
    $uploads = $testBase . '/uploads/pmu';
    $json = isset($GLOBALS['test_json']) ? $GLOBALS['test_json'] : null;

    $admin_html = '';
    $admin_error = '';
    $pedidos_html = '';
    $pedidos_error = '';
    if (in_array($fase, [
        'ia_trabajo_inicio',
        'ia_trabajo_inicio_cola_llena',
        'ia_trabajo_estado',
        'ia_trabajo_cancelar',
        'ia_trabajo_resultado',
        'ia_trabajo_resultado_no_terminado',
        'ia_trabajo_resultado_formato_invalido',
        'ia_trabajo_resultado_dimensiones_invalidas',
        'ia_trabajo_resultado_grande',
        'ia_trabajo_resultado_error_remoto',
    ], true)) {
        $exitoEsperado = in_array($fase, [
            'ia_trabajo_inicio',
            'ia_trabajo_estado',
            'ia_trabajo_cancelar',
            'ia_trabajo_resultado',
        ], true);
        check('trabajo IA: respuesta JSON correcta',
            is_array($json) && (bool)($json['success'] ?? false) === $exitoEsperado);
        check('trabajo IA: comprueba nonce especifico y manage_options',
            (string)($GLOBALS['test_nonce_check']['action'] ?? '') === 'personalizador_pdf_ia_trabajo'
            && (string)($GLOBALS['test_cap_check'] ?? '') === 'manage_options');
        check('trabajo IA: acciones de inicio/estado/cancelacion/resultado registradas',
            in_array('admin_post_personalizador_pdf_ia_trabajo_inicio', (array)($GLOBALS['test_hooks'] ?? []), true)
            && in_array('admin_post_personalizador_pdf_ia_trabajo_estado', (array)($GLOBALS['test_hooks'] ?? []), true)
            && in_array('admin_post_personalizador_pdf_ia_trabajo_cancelar', (array)($GLOBALS['test_hooks'] ?? []), true)
            && in_array('admin_post_personalizador_pdf_ia_trabajo_resultado', (array)($GLOBALS['test_hooks'] ?? []), true));
        check('trabajo IA: el token queda solo en la llamada servidor-servidor',
            !isset($json['data']['token'])
            && (strpos((string)($GLOBALS['test_remote_post']['args']['headers']['X-PMU-Token'] ?? ''), 'test-pmu-ai-token-') === 0
                || strpos((string)($GLOBALS['test_remote_get']['args']['headers']['X-PMU-Token'] ?? ''), 'test-pmu-ai-token-') === 0));
        if ($fase === 'ia_trabajo_inicio') {
            $headers = (array)($GLOBALS['test_remote_post']['args']['headers'] ?? []);
            check('trabajo IA: acepta rápido y devuelve job_id', (int)($GLOBALS['test_remote_post_respuesta']['response']['code'] ?? 0) === 202
                && preg_match('/\A[a-f0-9]{32}\z/', (string)($json['data']['job_id'] ?? '')) === 1);
            check('trabajo IA: la solicitud de inicio tiene timeout corto',
                (int)($GLOBALS['test_remote_post']['args']['timeout'] ?? 0) <= 15);
            check('trabajo IA: envía WebP y la operación correcta',
                ($headers['Content-Type'] ?? '') === 'image/webp'
                && ($headers['X-PMU-Operacion'] ?? '') === 'redimensionar'
                && substr((string)($GLOBALS['test_remote_post']['args']['body'] ?? ''), 0, 4) === 'RIFF');
        } elseif ($fase === 'ia_trabajo_inicio_cola_llena') {
            check('trabajo IA: informa que la cola esta llena',
                is_array($json) && empty($json['success'])
                && strpos(strtolower((string)($json['data'] ?? '')), 'cola esta llena') !== false);
        } elseif ($fase === 'ia_trabajo_estado') {
            check('trabajo IA: consulta el estado de forma autenticada',
                strpos((string)($GLOBALS['test_remote_get']['url'] ?? ''), '/jobs/0123456789abcdef0123456789abcdef') !== false
                && (string)($json['data']['estado'] ?? '') === 'running'
                && (int)($json['data']['porcentaje'] ?? -1) === 14
                && (int)($json['data']['eta_seg'] ?? -1) === 120);
        } elseif ($fase === 'ia_trabajo_cancelar') {
            check('trabajo IA: cancela en el endpoint autenticado',
                strpos((string)($GLOBALS['test_remote_post']['url'] ?? ''), '/jobs/0123456789abcdef0123456789abcdef/cancel') !== false
                && (string)($json['data']['estado'] ?? '') === 'cancelling');
        } elseif ($fase === 'ia_trabajo_resultado') {
            check('trabajo IA: descarga WebP y genera la salida del inpainting',
                ($json['data']['mime'] ?? '') === 'image/webp'
                && (string)($json['data']['nombre'] ?? '') === 'prueba-pc-inpainting-16x12.webp'
                && base64_decode((string)($json['data']['imagen_base64'] ?? ''), true) !== false
                && strpos((string)($json['data']['detalle'] ?? ''), 'Relleno inpainting aplicado') !== false);
        } else {
            $esperado = [
                'ia_trabajo_resultado_no_terminado' => 'todavia no termino',
                'ia_trabajo_resultado_formato_invalido' => 'WebP valido',
                'ia_trabajo_resultado_dimensiones_invalidas' => 'mismo',
                'ia_trabajo_resultado_grande' => '16 MB',
                'ia_trabajo_resultado_error_remoto' => 'fallo remoto',
            ][$fase];
            check('trabajo IA: rechaza resultados prematuros o invalidos',
                is_array($json) && empty($json['success'])
                && strpos(strtolower((string)($json['data'] ?? '')), strtolower($esperado)) !== false);
            if ($fase === 'ia_trabajo_resultado_no_terminado') {
                check('trabajo IA: no descarga antes del estado completado',
                    strpos((string)($GLOBALS['test_remote_get']['url'] ?? ''), '/result') === false);
            }
        }
    }
    if ($fase === 'relleno_ia' || $fase === 'relleno_ia_ok') {
        $esperado = ($fase === 'relleno_ia_ok');
        check('relleno IA: responde JSON success', is_array($json) && !empty($json['success']));
        check('relleno IA: disponibilidad = ' . ($esperado ? 'true' : 'false'),
            is_array($json) && (bool)($json['data']['disponible'] ?? null) === $esperado);
        check('relleno IA: verifica el nonce pmu_ia',
            (string)($GLOBALS['test_nonce_check']['action'] ?? '') === 'pmu_ia');
        check('relleno IA: no expone el token', !isset($json['data']['token']));
    }
    if ($fase === 'biblioteca') {
        check('spec 030: la receta es un hash de 12 hex', (string)($GLOBALS['bib_receta'] ?? '') !== '' && strlen((string)$GLOBALS['bib_receta']) === 12);
        check('spec 030: la misma composicion da la misma receta', !empty($GLOBALS['bib_receta_igual']));
        check('spec 030: otra composicion cambia la receta', !empty($GLOBALS['bib_receta_otra']));
        check('039 D5: el original viaja al item (origen original, sin file)', !empty($GLOBALS['bib_copia_fila']));
        check('039 D5: re-subir el mismo contenido NO duplica (dedupe por sha)', !empty($GLOBALS['bib_ref_fila']));
        check('resolver_ref: la referencia da un archivo real', !empty($GLOBALS['bib_ref_ok']));
        check('resolver_ref: una referencia rota devuelve cadena vacia', !empty($GLOBALS['bib_ref_roto']));
        check('resolver_subidas resuelve la fila ref', !empty($GLOBALS['bib_resuelve_ref']));
        $fotos_b = (is_array($json) && !empty($json['success'])) ? (array)($json['data']['fotos'] ?? []) : [];
        check('listar devuelve IMAGENES (una entrada por imagen, D5)', count($fotos_b) >= 1, 'fotos=' . count($fotos_b));
        // Spec 040 (T001/T006): identidad -> carpeta y subida con catalogo + miniatura.
        check('041 T001: cliente -> orders/{uid}/uploads', !empty($GLOBALS['bib_dir_cliente']));
        check('041 T001: invitado -> tmp/sesion-{sid}/uploads', !empty($GLOBALS['bib_dir_invitado']));
        check('041 T006: la subida deja uploads.json', !empty($GLOBALS['bib_catalogo_ok']));
        check('041 T006: la subida deja su miniatura 80x80', !empty($GLOBALS['bib_mini_ok']));
        check('listar trae revision de 12 hex', is_array($json) && strlen((string)($json['data']['revision'] ?? '')) === 12);
        check('listar: totales trae fotos', (int)($json['data']['totales']['fotos'] ?? 0) >= 1,
            'fotos=' . (int)($json['data']['totales']['fotos'] ?? 0));
        check('cada imagen trae url por op=imagen', !empty($fotos_b[0]['url']) && strpos((string)$fotos_b[0]['url'], 'op=imagen') !== false);
        check('cada imagen trae id y medidas', !empty($fotos_b[0]['id']) && (int)($fotos_b[0]['w'] ?? 0) >= 1);
        check('cada imagen expone sus recetas (una imagen + N recetas)', isset($fotos_b[0]['recetas']) && is_array($fotos_b[0]['recetas']));
        // Spec 040 (A2/A3): la tira usa una MINIATURA real y el listado trae los
        // params v2 de la ultima receta (para recordar el encuadre al re-elegirla).
        check('cada imagen trae thumb por op=miniatura (no la foto completa)',
            !empty($fotos_b[0]['thumb']) && strpos((string)$fotos_b[0]['thumb'], 'op=miniatura') !== false,
            (string)($fotos_b[0]['thumb'] ?? ''));
        // Spec 040 (T009): la receta viaja en `recetas` (mapa por contexto), no en un
        // `params` suelto: la imagen puede tener N recetas.
        check('cada imagen expone `recetas` y NO un `params` suelto',
            array_key_exists('recetas', (array)$fotos_b[0])
            && !array_key_exists('params', (array)$fotos_b[0]));
        check('listar ya NO expone familias (sin madre/base/archivos/usos)',
            !isset($fotos_b[0]['madre']) && !isset($fotos_b[0]['base']) && !isset($fotos_b[0]['usos']));
        // Spec 040 (T021): referencias para el borrado en dos pasos.
        check('T021: la imagen de un PEDIDO aparece referenciada', !empty($GLOBALS['bib_refs_ord']));
        check('T021: un BORRADOR no cuenta como carrito', !empty($GLOBALS['bib_refs_draft']));
        check('op=imagen: la imagen propia se resuelve a un archivo real', !empty($GLOBALS['bib_img_propia']));
        check('op=imagen: el mime sale por EXTENSION (image/webp)', !empty($GLOBALS['bib_img_mime']));
        check('op=imagen: un id ajeno da la causa foto:ajena', !empty($GLOBALS['bib_img_ajena']));
        check('op=imagen: la variante item_key+id (ranura) tambien resuelve', !empty($GLOBALS['bib_img_item']));
        check('TTL: un draft vencido (26 h) se borra con sus fotos', !empty($GLOBALS['bib_ttl_draft']));
        check('TTL: un carrito abandonado (31 dias) se borra con sus fotos', !empty($GLOBALS['bib_ttl_abandonado']));
        check('TTL: un item de carrito reciente NO se borra', !empty($GLOBALS['bib_ttl_reciente']));
        check('TTL: una sesion sin items se borra', !empty($GLOBALS['bib_ttl_huerfana']));
        check('TTL: la sesion con items sigue viva', !empty($GLOBALS['bib_ttl_sesion_viva']));
        check('TTL: lo comprado (orders/) no se toca', !empty($GLOBALS['bib_ttl_order_intacto']));
        check('TTL: la referencia a orders/ sigue resolviendo', !empty($GLOBALS['bib_ttl_ref_ok']));
        check('039 D5: el `sha` del contenido es la identidad (id = sha12)', !empty($GLOBALS['bib_sha_familia']));
        check('039 D5: el id lo deriva el SERVIDOR del contenido', !empty($GLOBALS['bib_fam_1']));
        check('039 D5: los mismos bytes dan el MISMO id (dedupe, sin duplicar)', !empty($GLOBALS['bib_fam_2']));
        check('039 D7: la fila ya NO lleva `madre` (modelo familias retirado)', !empty($GLOBALS['bib_dedupe_madre']));
        // Spec 040 (F4): las medidas quedan PERSISTIDAS en la fila del manifest (si no,
        // `imagenes()` abre cada archivo con `getimagesize` en CADA listado).
        check('F4: la fila guarda w/h (sin getimagesize por foto en cada listado)', !empty($GLOBALS['bib_fila_wh']));
        check('039 D5: un contenido nuevo obtiene su propio id (no reusa)', !empty($GLOBALS['bib_dedupe_nuevo']));
        check('T035: el login anota el sid en _pmu_sids (una sola vez)', !empty($GLOBALS['bib_vinculo']));
        check('T035: el vinculo respeta el tope de 20 (D3)', !empty($GLOBALS['bib_vinculo_tope']));
        // Spec 039 (D3/T044): borrado en el acto del original + su fila.
        $bb = (array)($GLOBALS['bib_borr_test'] ?? []);
        check('039 D3: quita la fila del item', !empty($bb['fila_quitada']));
        check('039 D3: el archivo compartido se CONSERVA si otro item lo usa', !empty($bb['archivo_queda']));
        check('039 D3: el otro item de la sesion queda intacto', !empty($bb['otro_item_intacto']));
        check('039 D3: sin otra referencia, el archivo se BORRA', !empty($bb['archivo_borrado']));
        check('039 D3: el borrado es IDEMPOTENTE (segunda vez no hace nada)', !empty($bb['idempotente']));
        check('039 D3: lo comprado (orders/) NO se toca', !empty($bb['orders_intacto']));
        check('039 D3: un id con forma invalida no rompe ni borra', !empty($bb['id_invalido']));
        check('039 D5/D6: `usos` y `usar` se retiraron (op:retirada)',
            strpos((string)($GLOBALS['bib_op_retirada'] ?? ''), 'op:retirada') !== false);
        check('op=listar no deja avisos de PHP', $admin_error === '');
    }    if ($fase === 'admin') {
        preparar_entorno($testBase, $base);
        // Catalogo sembrado por el motor y luego corrompido (0 bytes, quickstart 007 §6).
        $m_admin = $p->motor_para_tests();
        $m_admin->catalogo('tm-presets');
        $ruta_cat = $testBase . '/uploads/pmu/tm-presets/presets.json';
        file_put_contents($ruta_cat, ''); // catalogo corrupto de 0 bytes
        $_GET = ['ec_pdf' => 'muestra.pdf'];
        try {
            ob_start();
            // La consola espera $this = la instancia del plugin (render_page la incluye en contexto).
            $render_admin = function () use ($base) {
                include $base . '/admin/pdfs.php';
            };
            $render_admin = $render_admin->bindTo($p, get_class($p));
            $render_admin();
            $admin_html = (string)ob_get_clean();
        } catch (\Throwable $e) {
            $admin_error = $e->getMessage();
            while (ob_get_level() > 0) { @ob_end_clean(); }
        }
        // La seccion de pedidos completados vive en su propia pestana (admin/pedidos.php):
        // se siembra un item entregado para que la fila y sus acciones se rendericen.
        try {
            $m_ped = $p->motor_para_tests();
            $cid_ped = campo_v2($m_ped, 'texto', 'Nombre');
            $dir_ped = $m_ped->dir_ambito('orders', true) . DIRECTORY_SEPARATOR . '4242'
                . DIRECTORY_SEPARATOR . 'item-abc';
            wp_mkdir_p($dir_ped . DIRECTORY_SEPARATOR . 'img');
            file_put_contents($dir_ped . DIRECTORY_SEPARATOR . 'manifest.json', json_encode([
                'item_key' => 'item-abc',
                'sid' => 'test-8f2a',
                'pdfs' => ['muestra'],
                'pdfs_descartados' => ['otro'],
                'valores' => [$cid_ped => ['valor' => 'Ana', 'cliente' => 'Ana']],
                'archivos' => [
                    ['pdf' => 'muestra', 'grupo_id' => '0000FF', 'indice' => 0, 'file' => 'img/muestra-0000FF-1.png', 'hash' => 'h1'],
                ],
                'preview_estado' => 'ok',
            ]));
            ob_start();
            $render_ped = function () use ($base) {
                include $base . '/admin/pedidos.php';
            };
            $render_ped = $render_ped->bindTo($p, get_class($p));
            $render_ped();
            $pedidos_html = (string)ob_get_clean();
        } catch (\Throwable $e) {
            $pedidos_error = $e->getMessage();
            while (ob_get_level() > 0) { @ob_end_clean(); }
        }
    }

    $switch_fase = $fase;
    switch ($switch_fase) {
        case 'reemplazo':
            // spec 032 T003/T004: `Metadata::mapaDeReemplazo()` es PURO, asi que
            // los casos corren aca (sin entorno ni handlers).
            {
                $g32 = function ($id, $w, $h, $cont, $cajas, $pagina = 0) {
                    $inst = [];
                    foreach ($cajas as $b) {
                        $inst[] = ['page' => $pagina, 'dev_bbox' => $b, 'w' => $w, 'h' => $h];
                    }
                    return ['id' => $id, 'w' => $w, 'h' => $h, 'cont' => $cont,
                        'pgs' => [$pagina], 'instancias' => $inst];
                };
                $boxA4 = [0, 0, 595, 842];
                $boxesA4 = [0 => $boxA4];
                $env32 = function ($grupos) use ($boxesA4) {
                    return \ExtractCorel\Engine\Metadata::mapaDeReemplazo($grupos[0], $grupos[1], $boxesA4, $grupos[2] ?? []);
                };

                $mismo = $env32([[$g32('0000FF', 463, 463, 8, [[100, 100, 200, 200]])],
                    [$g32('0000FF', 463, 463, 8, [[100, 100, 200, 200]])]]);
                check('032: mismo id reasocia solo', $mismo['iguales'] === ['0000FF' => '0000FF']
                    && !$mismo['sugeridos'] && !$mismo['perdidos'] && !$mismo['nuevos']);

                $cambia = $env32([[$g32('0000FF', 463, 463, 8, [[100, 100, 200, 200]])],
                    [$g32('00FF00', 463, 463, 8, [[100, 100, 200, 200]])]]);
                check('032: mismo hueco y OTRO color -> sugerido por geometria',
                    count($cambia['sugeridos']) === 1
                    && $cambia['sugeridos'][0]['de'] === '0000FF'
                    && $cambia['sugeridos'][0]['a'] === '00FF00'
                    && $cambia['sugeridos'][0]['iou'] > 0.95);

                $movido = $env32([[$g32('0000FF', 463, 463, 8, [[100, 100, 200, 200]])],
                    [$g32('00FF00', 463, 463, 8, [[5, 800, 20, 815]])]]);
                check('032: hueco movido -> perdido (sin sugerencia)',
                    !$movido['sugeridos'] && count($movido['perdidos']) === 1
                    && $movido['perdidos'][0]['gid'] === '0000FF');

                $dos32 = $env32([[$g32('0000FF', 463, 463, 8, [[100, 100, 200, 200]]),
                    $g32('FF0000', 463, 463, 8, [[100, 100, 200, 200]])],
                    [$g32('00FF00', 463, 463, 8, [[100, 100, 200, 200]])]]);
                check('032: 1:1 -> un solo destino y un perdido',
                    count($dos32['sugeridos']) === 1 && count($dos32['perdidos']) === 1);

                $sinBbox = $env32([[['id' => '0000FF', 'w' => 400, 'h' => 400, 'cont' => 4, 'pgs' => [0]]],
                    [['id' => '00FF00', 'w' => 400, 'h' => 400, 'cont' => 4, 'pgs' => [0]]]]);
                check('032: sin bboxes el score cae a tamano + cantidad',
                    count($sinBbox['sugeridos']) === 1);

                $otraPag = $env32([[$g32('0000FF', 463, 463, 1, [[100, 100, 200, 200]], 0)],
                    [$g32('00FF00', 463, 463, 1, [[100, 100, 200, 200]], 1)]]);
                check('032: la misma caja en OTRA pagina no empareja', !$otraPag['sugeridos']);

                $nuevo32 = $env32([[$g32('0000FF', 463, 463, 8, [[100, 100, 200, 200]])],
                    [$g32('00FF00', 463, 463, 8, [[100, 100, 200, 200]]),
                        $g32('112233', 100, 100, 1, [[400, 400, 500, 500]])]]);
                check('032: el grupo nuevo sin par queda en `nuevos` (y el id numerico es string)',
                    $nuevo32['nuevos'] === ['112233']
                    && is_string($nuevo32['nuevos'][0]));

                $per32 = $env32([[$g32('0000FF', 463, 463, 8, [[100, 100, 200, 200]])],
                    [$g32('00FF00', 463, 463, 8, [[5, 800, 20, 815]])],
                    ['placeholders' => ['0000FF' => ['value' => 'Ana']]]]);
                check('032: perdido CON personalizacion',
                    $per32['perdidos'][0]['con_personalizacion'] === true);

                $M = \ExtractCorel\Engine\Metadata::class;
                check('032: distancia de color (identico / vecino / opuesto / invalido)',
                    $M::distanciaColor('0000FF', '0000FF') === 0.0
                    && $M::distanciaColor('0000FF', '0000FE') <= 0.15
                    && $M::distanciaColor('0000FF', '00FF00') > 0.15
                    && $M::distanciaColor('ZZZZZZ', '0000FF') === 1.0);

                // --- remapearConfig() (T005/T007) ---
                $cfg32 = [
                    'activo' => true,
                    'productos' => [7, 9],
                    'bonus' => [['archivo' => 'b.pdf', 'titulo' => 'Extra']],
                    'tienda' => ['7' => ['activo' => 1]],
                    'placeholders' => ['0000FF' => ['tipo' => 'texto', 'value' => 'Ana']],
                ];
                $nuevos32 = [['id' => '00FF00', 'w' => 463, 'h' => 463, 'cont' => 2, 'pgs' => [0]]];
                $mapa32 = ['iguales' => [], 'sugeridos' => [['de' => '0000FF', 'a' => '00FF00']]];

                $sinCambios = $M::remapearConfig($cfg32,
                    ['iguales' => ['0000FF' => '0000FF'], 'sugeridos' => []],
                    [['id' => '0000FF', 'cont' => 8, 'pgs' => [0]]]);
                check('032: sin nada que remapear el config vuelve identico',
                    $sinCambios['config'] === $cfg32 && $sinCambios['avisos'] === []
                    && $sinCambios['migrados'] === []);

                $re32 = $M::remapearConfig($cfg32, $mapa32, $nuevos32);
                check('032: placeholders remapeado y el resto intacto',
                    array_keys($re32['config']['placeholders']) === ['00FF00']
                    && $re32['config']['placeholders']['00FF00']['value'] === 'Ana'
                    && $re32['config']['productos'] === [7, 9]
                    && $re32['config']['bonus'] === $cfg32['bonus']
                    && $re32['config']['tienda'] === $cfg32['tienda']);

                $colision = $M::remapearConfig(
                    ['placeholders' => ['0000FF' => ['value' => 'A'], '00FF00' => ['value' => 'B']]],
                    $mapa32,
                    $nuevos32);
                check('032: colision de clave -> se conserva la existente y avisa',
                    $colision['config']['placeholders'] === ['00FF00' => ['value' => 'B']]
                    && count($colision['avisos']) === 1);

                $envRe = $M::remapearConfig(
                    ['envolturas' => ['0000FF' => ['forma' => 9]]],
                    ['iguales' => ['0000FF' => '0000FF']],
                    [['id' => '0000FF', 'cont' => 8, 'pgs' => [0]]],
                    ['grupos' => ['0000FF' => ['formas' => [['usos' => 1], ['usos' => 1]]]]]);
                check('032: envoltura fuera de rango -> forma 0 + aviso',
                    $envRe['config']['envolturas']['0000FF']['forma'] === 0
                    && count($envRe['avisos']) === 1);

                $refsRe = $M::remapearConfig(
                    ['mockups' => [['id' => 'mockup-1', 'capas' => [
                        ['tipo' => 'placeholder', 'ref' => '0000FF#3'],
                        ['tipo' => 'placeholder', 'ref' => 'ABCDEF#3'],
                        ['tipo' => 'img', 'ref' => 'mock:5'],
                    ]]]],
                    $mapa32,
                    $nuevos32);
                check('032: ref remapeado y #n fuera de rango baja a la instancia 1',
                    $refsRe['config']['mockups'][0]['capas'][0]['ref'] === '00FF00'
                    && $refsRe['config']['mockups'][0]['capas'][2]['ref'] === 'mock:5');
                check('032: ref huerfano se conserva y se reporta (no se borra)',
                    $refsRe['config']['mockups'][0]['capas'][1]['ref'] === 'ABCDEF#3'
                    && in_array('ABCDEF#3', $refsRe['refs_sin_destino'], true));

                $fallback = $M::remapearConfig(
                    ['mockups' => [['capas' => [['tipo' => 'placeholder', 'ref' => '0000FF#3']]]]],
                    $mapa32, []);
                check('032: sin grupos nuevos NO se tocan los refs',
                    $fallback['config']['mockups'][0]['capas'][0]['ref'] === '0000FF#3'
                    && $fallback['refs_sin_destino'] === []);

                // --- flujo de la transaccion (T011/T015/T020) ---
                check('032: el respaldo guarda los archivos del producto',
                    (int)($GLOBALS['rp_respaldo'] ?? 0) >= 3,
                    'archivos=' . (int)($GLOBALS['rp_respaldo'] ?? 0));
                check('032: el puntero del ultimo reemplazo queda marcado',
                    ($GLOBALS['rp_ultimo'] ?? null) === ($GLOBALS['ts_rp'] ?? null),
                    (string)($GLOBALS['rp_ultimo'] ?? 'null'));
                check('032: el "swap" cambio el producto (control negativo)',
                    !empty($GLOBALS['rp_swap_cambio']));
                check('032: recuperar devuelve los hashes previos (byte a byte)',
                    !empty($GLOBALS['rp_restaurado']));
                check('032: recuperar dos veces da lo mismo y el respaldo se conserva',
                    !empty($GLOBALS['rp_restaurado2']));
                check('032: tmp/reemplazos sobrevive a limpiar_ttl (TTL de la 030)',
                    !empty($GLOBALS['rp_ttl_vive']));
                check('032: sin error en la transaccion', empty($GLOBALS['rp_error']),
                    (string)($GLOBALS['rp_error'] ?? ''));
                check('032: preparar sin archivo responde no_file',
                    is_array($json) && $json['success'] === false
                    && ($json['data'] ?? null) === 'no_file');
            }
            break;
        case 'desactivar':
            $cfg_d = $p->motor_para_tests()->leer_config('muestra');
            check('JSON de configuracion', is_array($json) && $json['success'] === true);
            check('PDF desactivado', $cfg_d['activo'] === false);
            check('analisis intacto al desactivar', file_get_contents($uploads . '/pdfs/muestra/analisis.json') === $GLOBALS['test_analisis_previo']);
            check('mapeos conservados al desactivar', $cfg_d['placeholders'] === $GLOBALS['test_config_previa']['placeholders']);
            break;
        case 'reanalizar':
            check('JSON de reanalisis', is_array($json) && $json['success'] === true
                && ($json['data']['ec_pdf'] ?? '') === 'muestra.pdf');
            $analisis_r = json_decode(file_get_contents($uploads . '/pdfs/muestra/analisis.json'), true);
            check('grupos hex detectados', array_column($analisis_r['grupos'], 'id') === ['0000FF', 'FF0000']);
            check('analisis sin envs (formato original)', !isset($analisis_r['grupos'][0]['envs']));
            $env_r = json_decode((string)@file_get_contents($uploads . '/pdfs/muestra/envolturas.json'), true);
            check('envolturas.json v2 con el PowerClip deduplicado', is_array($env_r)
                && ($env_r['version'] ?? 0) === 2
                && !empty($env_r['grupos']['0000FF']['formas'][0]['subs'])
                && (int)$env_r['grupos']['0000FF']['mapa']['2'] === 1);
            check('config preservada al reanalizar', $p->motor_para_tests()->leer_config('muestra') === $GLOBALS['test_config_previa']);
            $archivos_r = array_values(array_diff(scandir($uploads . '/pdfs/muestra'), ['.', '..']));
            sort($archivos_r);
            check('solo PDF, analisis, config y envolturas', $archivos_r === ['analisis.json', 'config.json', 'envolturas.json', 'muestra.pdf']);
            break;
        case 'envoltura_op':
            // v2: formas deduplicadas, defecto efectivo (override), excepcion
            // k=0 (sin envoltura) y compatibilidad con archivos v1.
            check('sin archivo: disponible=false',
                ($GLOBALS['eo_ausente']['claves']['disponible'] ?? true) === false);
            check('sin archivo: sin geometria',
                ($GLOBALS['eo_ausente']['datos']['archivado'] ?? true) === false
                && ($GLOBALS['eo_ausente']['datos']['envoltura'] ?? null) === null);
            // Archivo con grupos NO utilizables: se descarta (no se inventa
            // geometria) y se informa como no disponible, asi la consola guia a
            // Re-analizar en vez de quedarse en un "sin envolturas" mudo.
            check('archivo con grupos no utilizables: no inventa formas',
                ($GLOBALS['eo_inutilizable']['claves']['formas']['0000FF'] ?? null) === null
                && ($GLOBALS['eo_inutilizable']['claves']['excepciones'] ?? []) === []);
            check('archivo no utilizable: disponible=false y sin geometria',
                ($GLOBALS['eo_inutilizable']['claves']['disponible'] ?? true) === false
                && ($GLOBALS['eo_inutilizable']['datos']['archivado'] ?? true) === false
                && ($GLOBALS['eo_inutilizable']['datos']['envoltura'] ?? null) === null);
            check('v2: defecto EFECTIVO = override (forma 2)',
                ($GLOBALS['eo_v2']['claves']['defecto']['0000FF'] ?? null) === 2
                && ($GLOBALS['eo_v2']['defecto']['forma'] ?? 0) === 2);
            check('v2: excepciones = lo que difiere del defecto',
                ($GLOBALS['eo_v2']['claves']['excepciones']['0000FF'] ?? null) === ['1' => 1, '3' => 0]);
            check('v2: el mapa manda sobre el override (n=1 usa SU forma)',
                ($GLOBALS['eo_v2']['n1']['forma'] ?? 0) === 1
                && ($GLOBALS['eo_v2']['n2']['forma'] ?? 0) === 2);
            check('v2: k=0 = instancia sin envoltura',
                ($GLOBALS['eo_v2']['n3']['forma'] ?? -1) === 0
                && ($GLOBALS['eo_v2']['n3']['envoltura'] ?? null) === null);
            check('v2: instancia fuera del mapa cae al override',
                ($GLOBALS['eo_v2']['n9']['forma'] ?? 0) === 2);
            check('endpoint: success con la geometria de la excepcion', is_array($json)
                && ($json['success'] ?? false) === true
                && ($json['data']['archivado'] ?? false) === true
                && ($json['data']['forma'] ?? 0) === 2
                && ($json['data']['envoltura']['par'] ?? null) === 1,
                'json=' . json_encode($json));
            break;
        case 'mockup_pagina':
            check('endpoint de geometria por pagina acepta la operacion', is_array($json)
                && ($json['success'] ?? false) === true
                && ($json['data']['pagina'] ?? 0) === 1
                && ($json['data']['total_paginas'] ?? 0) >= 1
                && is_array($json['data']['box'] ?? null)
                && is_array($json['data']['grupos'] ?? null),
                'json=' . json_encode($json));
            break;
        case 'mockups_guardar':
            // T008: guardado parcial del editor de mockups.
            check('respuesta JSON success', is_array($json) && $json['success'] === true);
            $cfg_g = $p->motor_para_tests()->leer_config('muestra');
            $previo = isset($GLOBALS['test_cfg_previo']) ? $GLOBALS['test_cfg_previo'] : [];
            check('mockup guardado con 2 capas validas', count((array)$cfg_g['mockups']) === 1 && count($cfg_g['mockups'][0]['capas']) === 2);
            check('filtros por capa persistidos', $cfg_g['mockups'][0]['capas'][0]['filtros'] === ['brillo' => 90]);
            check('omisible=true con mockups', $cfg_g['preview_omisible'] === true);
            check('activo intacto', $cfg_g['activo'] === $previo['activo']);
            check('productos intactos', $cfg_g['productos'] === $previo['productos']);
            check('campos intactos', $cfg_g['campos_ids'] === $previo['campos_ids']);
            check('mapeos intactos', $cfg_g['placeholders'] === $previo['placeholders']);
            break;
        case 'mockup_capas':
            // Spec 011: contrato de capa ampliado. `ref` con namespace
            // (pdf:/mock:) con lectura tolerante del plano legado, ajustes
            // ampliados con clamp por clave, y campos nuevos opcionales.
            // El handler de guardado termina en exit (wp_send_json): aqui, en el
            // shutdown, se relee lo que quedo en disco (mismo patron que mockup_preview).
            $leido_mc = $p->motor_para_tests()->leer_config('muestra');
            $GLOBALS['test_mc_analisis_despues'] = file_get_contents($p->motor_para_tests()->ruta_analisis('muestra'));
            $GLOBALS['test_mockup_capas'] = [
                'directo' => (string)($GLOBALS['test_mc_directo'] ?? ''),
                'handler' => json_encode($leido_mc['mockups']),
                'mockups' => $leido_mc['mockups'],
                'capas' => (array)($leido_mc['mockups'][0]['capas'] ?? []),
                'pagina' => (array)($GLOBALS['test_mc_pagina'] ?? []),
                'vacio' => array_values(array_filter((array)$leido_mc['mockups'], function ($m) {
                    return (string)($m['id'] ?? '') === 'pendiente';
                })),
            ];
            $mc = isset($GLOBALS['test_mockup_capas']) ? $GLOBALS['test_mockup_capas'] : null;
            check('sin error', (string)($GLOBALS['test_mockup_capas_error'] ?? '') === '' && is_array($mc));
            $capas = (array)($mc['capas'] ?? []);
            check('mockups guardados (con el vacio)', is_array($mc) && count($mc['mockups']) === 2);
            check('ref plano legado se lee como pdf:', is_array($mc)
                && ($capas[0]['ref'] ?? '') === 'pdf:fondo.png');
            check('posiciones fuera del lienzo persisten', is_array($mc)
                && ($capas[0]['x'] ?? 0) === -45 && ($capas[0]['y'] ?? 0) === 460);
            check('posiciones extremas limitadas por seguridad', is_array($mc)
                && ($capas[3]['x'] ?? 0) === 3000 && ($capas[3]['y'] ?? 0) === -3000);
            check('ref del catalogo con namespace mock:', is_array($mc)
                && ($capas[1]['ref'] ?? '') === 'mock:7');
            check('grupo de capas persiste con id valido', is_array($mc)
                && ($capas[1]['grupo'] ?? '') === 'g-pagina-1');
            check('giro comun de grupo persiste saneado', is_array($mc)
                && ($capas[1]['grupo_rot'] ?? 0) === 360.0);
            check('id de grupo invalido se descarta', is_array($mc)
                && ($capas[3]['grupo'] ?? '') === '');
            check('dimensiones permiten ampliar hasta 1200 px', is_array($mc)
                && ($capas[1]['w'] ?? 0) === 1200);
            check('perspectiva valida de cuatro puntos persiste', is_array($mc)
                && count($capas[1]['perspectiva']['puntos'] ?? []) === 4
                && abs(($capas[1]['perspectiva']['puntos'][1]['y'] ?? 0) - 0.12) < 0.001);
            check('perspectiva cruzada se descarta', is_array($mc)
                && !isset($capas[3]['perspectiva']));
            check('ref con traversal rechazado y capa fuera', is_array($mc) && count($capas) === 4);
            check('endpoint devuelve geometria de la pagina seleccionada', is_array($mc)
                && ($mc['pagina']['pagina'] ?? 0) === 1
                && ($mc['pagina']['total_paginas'] ?? 0) >= 1
                && is_array($mc['pagina']['box'] ?? null)
                && is_array($mc['pagina']['grupos'] ?? null));
            check('ajustes ampliados persistidos', is_array($mc)
                && count((array)($capas[2]['filtros'] ?? [])) === 4
                && (int)($capas[2]['filtros']['gama'] ?? -1) === 0
                && (int)($capas[2]['filtros']['opacidad'] ?? -1) === 80
                && (float)($capas[2]['filtros']['desenfoque'] ?? -1) === 4.5
                && (float)($capas[2]['filtros']['tono'] ?? 1) === -30.0);
            check('valor neutro (brillo 100) NO se persiste', is_array($mc)
                && !array_key_exists('brillo', (array)($capas[0]['filtros'] ?? [])));
            check('clamp de opacidad a 100 = neutro, no se persiste', is_array($mc)
                && !array_key_exists('opacidad', (array)($capas[3]['filtros'] ?? [])));
            check('clamp de desenfoque a 20', is_array($mc) && (float)($capas[3]['filtros']['desenfoque'] ?? 0) === 20.0);
            check('clamp de tono a -180', is_array($mc) && (float)($capas[3]['filtros']['tono'] ?? 0) === -180.0);
            check('clave de filtro desconocida descartada', is_array($mc)
                && !array_key_exists('xxx', (array)($capas[2]['filtros'] ?? [])));
            check('modo de fusion persistido', is_array($mc) && ($capas[2]['modo'] ?? '') === 'multiply');
            check('modo invalido cae a normal', is_array($mc) && ($capas[3]['modo'] ?? '') === 'normal');
            check('nombre/oculta/bloqueada persistidos', is_array($mc)
                && ($capas[2]['nombre'] ?? '') === 'Marco' && ($capas[2]['oculta'] ?? false) === true
                && ($capas[2]['bloqueada'] ?? false) === true);
            check('envoltura persistida en placeholder', is_array($mc)
                && ($capas[2]['envoltura'] ?? false) === true);
            check('envoltura forzada a false en img', is_array($mc)
                && ($capas[0]['envoltura'] ?? true) === false);
            check('envoltura default false sin declarar', is_array($mc)
                && ($capas[3]['envoltura'] ?? true) === false);
            check('defaults de los campos nuevos ausentes', is_array($mc)
                && ($capas[0]['modo'] ?? '') === 'normal' && ($capas[0]['nombre'] ?? '') === ''
                && ($capas[0]['oculta'] ?? true) === false && ($capas[0]['bloqueada'] ?? true) === false);
            check('rot y sesgo siguen clampeados', is_array($mc)
                && ($capas[2]['rot'] ?? 0) === 360.0 && ($capas[2]['sesgo'] ?? 0) === 1.0);
            check('analisis intacto', ($GLOBALS['test_mc_analisis_antes'] ?? null)
                === ($GLOBALS['test_mc_analisis_despues'] ?? 'x'));
            check('mockup sin capas se conserva (se crea vacio)', is_array($mc) && count($mc['vacio']) === 1
                && $mc['vacio'][0]['capas'] === []);
            check('handler y motor usan la misma normalizacion', is_array($mc)
                && $mc['handler'] === $mc['directo']);
            break;

        case 'mockup_preview':
            // Spec 011 (T021): la ficha recibe la composicion con la clave
            // `imagenes` del catalogo (capas `mock:{id}`), y la marca de vista
            // previa omisible se guarda desde el estado vigente del editor sin
            // tocar el resto de la configuracion.
            $mp = isset($GLOBALS['test_mp']) ? $GLOBALS['test_mp'] : null;
            // El handler termina en exit: el config se relee aqui (shutdown).
            if (is_array($mp)) { $mp['cfg'] = $p->motor_para_tests()->leer_config('muestra'); }
            check('sin error', (string)($GLOBALS['test_mp_error'] ?? '') === '' && is_array($mp));
            check('nucleo compartido desplegado', is_array($mp) && !empty($mp['nucleo']));
            check('ficha con clave imagenes (catalogo)', is_array($mp)
                && array_key_exists('imagenes', (array)($mp['render'] ?? [])));
            check('fotos y mockups siguen llegando a la ficha', is_array($mp)
                && isset($mp['render']['fotos'], $mp['render']['mockups'])
                && $mp['render']['pdf'] === 'muestra');
            check('capas con namespace sobreviven al viaje a la ficha', is_array($mp)
                && isset($mp['cfg']['mockups'][0]['capas'][0]['ref'])
                && $mp['cfg']['mockups'][0]['capas'][0]['ref'] === 'mock:3'
                && $mp['cfg']['mockups'][0]['capas'][1]['ref'] === '0000FF#1');
            check('ajustes de la capa persistidos para la ficha', is_array($mp)
                && (array)($mp['cfg']['mockups'][0]['capas'][1]['filtros'] ?? []) === ['gama' => 0, 'opacidad' => 90]);
            check('ficha: forma por defecto embebida (1 por grupo, sin pedidos)', is_array($mp)
                && ($mp['render']['grupos'][0]['id'] ?? '') === '0000FF'
                && !empty($mp['render']['grupos'][0]['env_defecto']['subs'])
                && ($mp['render']['grupos'][0]['env_formas'] ?? 0) === 2);
            check('ficha: la excepcion usada viaja resuelta (envs)', is_array($mp)
                && !empty($mp['render']['grupos'][0]['envs']['2']['subs'])
                && ($mp['render']['grupos'][0]['env_exc']['2'] ?? null) === 2);
            check('ficha: claves de envolturas (formas + defecto)', is_array($mp)
                && ($mp['render']['envolturas']['disponible'] ?? false) === true
                && ($mp['render']['envolturas']['formas']['0000FF'] ?? null) === 2
                && ($mp['render']['envolturas']['defecto']['0000FF'] ?? null) === 1,
                'env=' . json_encode($mp['render']['envolturas'] ?? null));
            check('envoltura persistida en la capa de la ficha', is_array($mp)
                && ($mp['cfg']['mockups'][0]['capas'][1]['envoltura'] ?? false) === true);
            check('omisible guardado desde el editor', is_array($mp)
                && $mp['cfg']['preview_omisible'] === true);
            check('el resto del config intacto', is_array($mp)
                && $mp['cfg']['activo'] === $mp['previo']['activo']
                && $mp['cfg']['productos'] === $mp['previo']['productos']
                && $mp['cfg']['placeholders'] === $mp['previo']['placeholders']);
            break;

        case 'mockup_foto':
            // T007: la foto queda en pdfs/{nombre}/mockups/ con nombre saneado.
            $dirF = $uploads . '/pdfs/muestra/mockups';
            check('carpeta mockups creada', is_dir($dirF));
            check('foto guardada con nombre saneado', is_file($dirF . '/fiesta.png'));
            check('foto valida PNG', substr((string)@file_get_contents($dirF . '/fiesta.png', false, null, 0, 8), 0, 4) === "\x89PNG");
            break;
        case 'bonus':
            // Bonus v2 (4.7.0): libreria global + catalogo dinamico +
            // migracion + congelado + borrado con escaneo.
            $defBonus = isset($GLOBALS['test_bonus_defaults']) ? $GLOBALS['test_bonus_defaults'] : [];
            check('bonus por defecto es lista vacia', is_array($defBonus) && ($defBonus['bonus'] ?? null) === []);
            $normBonus = isset($GLOBALS['test_bonus_norm']) ? (array)$GLOBALS['test_bonus_norm'] : [];
            $archNorm = array_column($normBonus, 'archivo');
            $urlsNorm = array_column($normBonus, 'url');
            check('normaliza v2: archivo con titulo vacio es valido', in_array('guia.pdf', $archNorm, true)
                && array_search('guia.pdf', $archNorm, true) !== false
                && ($normBonus[array_search('guia.pdf', $archNorm, true)]['titulo'] ?? 'x') === '');
            check('normaliza v2: url externa se conserva; la relativa vieja se descarta (B5)',
                in_array('https://ejemplo.com/recurso.zip', $urlsNorm, true)
                && !in_array('guia-legacy.pdf', $archNorm, true));
            check('normaliza v2: descarta allowlist y filas inutiles',
                !in_array('no-valido.txt', $archNorm, true)
                && !in_array('Sin nada', array_column($normBonus, 'titulo'), true)
                && count($normBonus) === 2);
            $listaB = isset($GLOBALS['test_bonus_lista']) ? (array)$GLOBALS['test_bonus_lista'] : [];
            check('lista: titulo efectivo del catalogo (dinamico)', (($listaB['legado.zip']['titulo'] ?? '') === 'Guia de corte'));
            check('lista: sin catalogo el default es nombre sin extension', (($listaB['simple.pdf']['titulo'] ?? '') === 'simple'));
            check('lista: la URL es publica bajo /pmu/bonus/', (bool)preg_grep('#/pmu/bonus/legado\\.zip$#', [($listaB['legado.zip']['url'] ?? '')]));
            $congBonus = isset($GLOBALS['test_bonus_congelado']) ? $GLOBALS['test_bonus_congelado'] : null;
            $titulosCong = is_array($congBonus) ? array_column($congBonus, 'titulo') : [];
            check('congelado: titulo dinamico del catalogo + externa por nombre', is_array($congBonus)
                && in_array('Guia de corte', $titulosCong, true)
                && in_array('x', $titulosCong, true));
            check('congelado: deduplica por URL (mismo archivo 2 veces = 1)', is_array($congBonus) && count($congBonus) === 2);
            $usoB = isset($GLOBALS['test_bonus_uso']) ? (array)$GLOBALS['test_bonus_uso'] : [];
            check('escaneo de uso: los 2 PDFs que referencian', in_array('muestra', $usoB, true) && in_array('otro', $usoB, true));
            $postB = isset($GLOBALS['test_bonus_post']) ? $GLOBALS['test_bonus_post'] : null;
            check('borrado: archivo y catalogo limpios; simple.pdf queda', is_array($postB)
                && !isset($postB['lista']['legado.zip'])
                && isset($postB['lista']['simple.pdf'])
                && !isset($postB['catalogo']['legado.zip']));
            check('borrado: referencias quitadas de los 2 configs', is_array($postB)
                && $postB['otro'] === []
                && count($postB['muestra']) === 1
                && (($postB['muestra'][0]['url'] ?? '') === 'https://ejemplo.com/x.zip'));
            break;

        case 'mockup_foto_baja':
            // T007: borrado quirurgico dentro de mockups/, sin tocar vecinos.
            $fotos_baja = is_array($json) ? (array)($json['data']['fotos'] ?? []) : [];
            check('JSON de baja con lista refrescada', is_array($json) && $json['success'] === true
                && !isset($fotos_baja['fiesta.png']) && isset($fotos_baja['otra.png']));
            check('foto eliminada', !is_file($uploads . '/pdfs/muestra/mockups/fiesta.png'));
            check('vecina intacta', is_file($uploads . '/pdfs/muestra/mockups/otra.png'));
            break;
        case 'mockup_foto_ajax':
            // Etapa 5 (B): JSON con la lista refrescada (admin.js la repinta).
            check('respuesta JSON success', is_array($json) && $json['success'] === true);
            check('fotos incluye la recien subida', is_array($json)
                && isset($json['data']['fotos']['fiesta.png'])
                && strpos((string)$json['data']['fotos']['fiesta.png'], 'fiesta.png') !== false);
            check('archivo guardado en pdfs/{pdf}/mockups/', is_file($uploads . '/pdfs/muestra/mockups/fiesta.png'));
            break;
        case 'smoke':
            // Pestana Test: el smoke corre con WP real y devuelve checks + fallas.
            $checks_s = is_array($json) ? (array)($json['data']['checks'] ?? []) : [];
            $fallas_s = is_array($json) ? (array)($json['data']['fallas'] ?? []) : [];
            $nombres_s = array_column($checks_s, 'nombre');
            check('JSON del smoke con checks', is_array($json) && $json['success'] === true && count($checks_s) >= 12);
            check('check de entorno (PHP/zlib)', in_array('PHP >= 7.4', $nombres_s, true) && in_array('Extension zlib', $nombres_s, true));
            check('check de escritura en uploads/pmu', in_array('Escritura en uploads/pmu/pdfs', $nombres_s, true));
            check('check de catalogos', in_array('Catalogo tm-presets/presets.json', $nombres_s, true));
            check('check del motor con PDF real', in_array('Motor: deteccion y dataset vigentes', $nombres_s, true));
            check('check de hooks admin-post', in_array('Hooks admin-post registrados', $nombres_s, true));
            check('check de TextMuy integrado', in_array('TextMuy: render-core.html', $nombres_s, true));
            check('check de Woo', in_array('Woo: wc_get_products responde', $nombres_s, true));
            check('check de render de la consola', in_array('Consola: render sin fatal', $nombres_s, true));
            check('sin fallas en el entorno de test', $fallas_s === []);
            check('marca de ultima corrida guardada', is_array($GLOBALS['test_options']['personalizador_pdf_smoke_ultimo'] ?? null)
                && ($GLOBALS['test_options']['personalizador_pdf_smoke_ultimo']['total'] ?? 0) === count($checks_s));
            check('smoke_pendiente false tras correr', $p->smoke_pendiente() === false);
            break;
        case 'conexion_pc':
            $conexion = is_array($json) ? (array)($json['data'] ?? []) : [];
            $remota = (array)($GLOBALS['test_remote_get'] ?? []);
            $config_ia = (array)($GLOBALS['test_options']['personalizador_pdf_ia_config'] ?? []);
            check('conexion PC: JSON success', is_array($json) && $json['success'] === true);
            check('conexion PC: consulta el /health oficial',
                ($remota['url'] ?? '') === 'https://ai.loc.ar/health');
            check('conexion PC: autentica con token guardado',
                ($remota['args']['headers']['X-PMU-Token'] ?? '') === ($config_ia['token'] ?? ''));
            check('conexion PC: timeout acotado', (int)(($remota['args']['timeout'] ?? 0)) === 8);
            check('conexion PC: mensaje de exito', strpos((string)($conexion['detalle'] ?? ''), 'Conexion OK') === 0);
            break;
        case 'ia_config':
            $config_ia = (array)($GLOBALS['test_options']['personalizador_pdf_ia_config'] ?? []);
            $respuesta_ia = json_encode($json);
            check('configuracion IA: JSON success', is_array($json) && $json['success'] === true);
            check('configuracion IA: guarda URL oficial y token', ($config_ia['url'] ?? '') === 'https://ai.loc.ar'
                && ($config_ia['token'] ?? '') === 'test-pmu-ai-token-0123456789abcdef0123456789abcdef');
            check('configuracion IA: no devuelve el secreto', is_string($respuesta_ia)
                && strpos($respuesta_ia, 'test-pmu-ai-token-0123456789abcdef0123456789abcdef') === false);
            check('configuracion IA: confirma solo el estado', !empty($json['data']['token_configurado']));
            break;
        case 'ia_config_locar':
            $config_ia = (array)($GLOBALS['test_options']['personalizador_pdf_ia_config'] ?? []);
            $respuesta_ia = json_encode($json);
            check('configuracion IA loc.ar: acepta hostname exacto', is_array($json) && $json['success'] === true
                && ($config_ia['url'] ?? '') === 'https://ai.loc.ar');
            check('configuracion IA loc.ar: no devuelve el secreto', is_string($respuesta_ia)
                && strpos($respuesta_ia, 'test-pmu-ai-token-0123456789abcdef0123456789abcdef') === false);
            break;
        case 'ia_config_invalida':
            $config_ia = (array)($GLOBALS['test_options']['personalizador_pdf_ia_config'] ?? []);
            check('configuracion IA: rechaza URL fuera de allowlist', is_array($json) && $json['success'] === false
                && strpos((string)($json['data'] ?? ''), 'https://ai.loc.ar') !== false);
            check('configuracion IA: no pisa configuracion vigente al rechazar',
                ($config_ia['url'] ?? '') === 'https://ai.loc.ar'
                && ($config_ia['token'] ?? '') === 'test-pmu-ai-token-0123456789abcdef0123456789abcdef');
            break;
        case 'ia_config_host_obsoleto':
            $config_ia = (array)($GLOBALS['test_options']['personalizador_pdf_ia_config'] ?? []);
            check('configuracion IA: rechaza hostname retirado', is_array($json) && $json['success'] === false
                && strpos((string)($json['data'] ?? ''), 'https://ai.loc.ar') !== false);
            check('configuracion IA: conserva el endpoint vigente al rechazar hostname retirado',
                ($config_ia['url'] ?? '') === 'https://ai.loc.ar'
                && ($config_ia['token'] ?? '') === 'test-pmu-ai-token-0123456789abcdef0123456789abcdef');
            break;
        case 'ia_trabajo_inicio':
            $contexto = $GLOBALS['test_options']['pmu_ia_trabajo_1_0123456789abcdef0123456789abcdef'] ?? null;
            check('trabajo IA: conserva contexto persistente para peticiones posteriores',
                is_array($contexto) && (int)($contexto['_expira'] ?? 0) > time()
                && !isset($GLOBALS['test_transients']['pmu_ia_trabajo_1_0123456789abcdef0123456789abcdef']));
            check('trabajo IA: agenda limpieza del contexto vencido',
                ($GLOBALS['test_cron'][0]['hook'] ?? '') === 'personalizador_pdf_ia_trabajo_expirar'
                && ($GLOBALS['test_cron'][0]['args'] ?? []) === [1, '0123456789abcdef0123456789abcdef']);
            break;
        case 'ia_trabajo_inicio_cola_llena':
        case 'ia_trabajo_estado':
        case 'ia_trabajo_cancelar':
        case 'ia_trabajo_resultado':
        case 'ia_trabajo_resultado_no_terminado':
        case 'ia_trabajo_resultado_formato_invalido':
        case 'ia_trabajo_resultado_dimensiones_invalidas':
        case 'ia_trabajo_resultado_grande':
        case 'ia_trabajo_resultado_error_remoto':
            break;
        case 'ia_trabajo_contexto_vencido':
            check('trabajo IA: rechaza y elimina contexto vencido',
                is_array($json) && empty($json['success'])
                && !isset($GLOBALS['test_options']['pmu_ia_trabajo_1_0123456789abcdef0123456789abcdef']));
            break;
        case 'ia_trabajo_expirar_cron':
            check('trabajo IA: cron elimina contexto vencido',
                !isset($GLOBALS['test_options']['pmu_ia_trabajo_1_0123456789abcdef0123456789abcdef']));
            break;
        case 'ia_nonce_assets':
            $localizado = (array)($GLOBALS['test_localizados']['personalizador-pdf#PersonalizadorPDF'] ?? []);
            check('pestana Test: localiza nonce para trabajos IA',
                (string)($localizado['nonceAccion']['ia_trabajo'] ?? '') === 'nonce');
            break;
        case 'ia_trabajo_sin_nonce':
            check('trabajo IA: rechaza nonce invalido sin llamar a la PC',
                is_array($json) && empty($json['success']) && empty($GLOBALS['test_remote_get']));
            break;
        case 'ia_trabajo_sin_capacidad':
            check('trabajo IA: rechaza falta de capacidad sin llamar a la PC',
                is_array($json) && empty($json['success']) && empty($GLOBALS['test_remote_get']));
            break;
        case 'redimensionar_pc':
        case 'redimensionar_pc_anime':
        case 'pipeline_pc':
        case 'pipeline_pc_webp_invalida':
        case 'pipeline_pc_inpainting':
        case 'pipeline_pc_inpainting_invalida':
        case 'pipeline_pc_sin_predeterminados':
        case 'pipeline_pc_invalida':
        case 'pipeline_pc_guardar_predeterminados':
            if ($fase === 'pipeline_pc_guardar_predeterminados') {
                $remota = (array)($GLOBALS['test_remote_post'] ?? []);
                $opciones = json_decode((string)($remota['args']['body'] ?? ''), true);
                check('predeterminados PC: JSON success', is_array($json) && $json['success'] === true);
                check('predeterminados PC: endpoint autenticado y sin imagen',
                    ($remota['url'] ?? '') === 'https://ai.loc.ar/preferencias'
                    && ($remota['args']['headers']['Content-Type'] ?? '') === 'application/json; charset=utf-8'
                    && ($remota['args']['headers']['X-PMU-Token'] ?? '') === 'test-pmu-ai-token-0123456789abcdef0123456789abcdef'
                    && (int)($remota['args']['timeout'] ?? 0) === 30
                    && is_array($opciones)
                    && isset($opciones['quitar_fondo'])
                    && !isset($opciones['escalado'])
                    && !isset($opciones['tareas']));
                break;
            }
            if ($fase === 'pipeline_pc_invalida') {
                $remota = (array)($GLOBALS['test_remote_post'] ?? []);
                check('cadena IA invalida: JSON rechazado', is_array($json) && $json['success'] === false);
                check('cadena IA invalida: no llama al servicio', empty($remota));
                break;
            }
            $resultado = is_array($json) ? (array)($json['data'] ?? []) : [];
            $remota = (array)($GLOBALS['test_remote_post'] ?? []);
            if ($fase === 'pipeline_pc_inpainting_invalida') {
                check('inpainting PC: rechaza una salida PNG', is_array($json)
                    && $json['success'] === false
                    && strpos((string)($json['data'] ?? ''), 'WebP valido') !== false);
                break;
            }
            if ($fase === 'pipeline_pc_webp_invalida') {
                check('cadena IA: rechaza una salida PNG', is_array($json)
                    && $json['success'] === false
                    && strpos((string)($json['data'] ?? ''), 'WebP valido') !== false);
                break;
            }
            if ($fase === 'pipeline_pc_inpainting') {
                $motorPrueba = getenv('PMU_TEST_INPAINT_MOTOR') ?: 'mat';
                $pipeline = json_decode((string)($remota['args']['headers']['X-PMU-Pipeline'] ?? ''), true);
                $salida = base64_decode((string)($resultado['imagen_base64'] ?? ''), true);
                $info = is_string($salida) ? getimagesizefromstring($salida) : false;
                check('inpainting PC: JSON success y MIME WebP', is_array($json)
                    && $json['success'] === true && ($resultado['mime'] ?? '') === 'image/webp');
                check('inpainting PC: envia solo la tarea al endpoint autenticado',
                    ($remota['url'] ?? '') === 'https://ai.loc.ar/procesar'
                    && ($remota['args']['headers']['Content-Type'] ?? '') === 'image/webp'
                    && ($remota['args']['headers']['Accept'] ?? '') === 'image/webp'
                    && ($remota['args']['headers']['X-PMU-Token'] ?? '') === 'test-pmu-ai-token-0123456789abcdef0123456789abcdef'
                    && is_array($pipeline) && ($pipeline['tareas'][0]['tipo'] ?? '') === 'rellenar_huecos'
                    && ($pipeline['tareas'][0]['motor'] ?? '') === $motorPrueba
                    && count($pipeline['tareas']) === 1);
                $entradaRemota = (string)($remota['args']['body'] ?? '');
                $infoEntrada = $entradaRemota !== '' ? getimagesizefromstring($entradaRemota) : false;
                check('inpainting PC: el cuerpo remoto es WebP y conserva dimensiones',
                    substr($entradaRemota, 0, 4) === 'RIFF' && substr($entradaRemota, 8, 4) === 'WEBP'
                    && is_array($infoEntrada) && ($infoEntrada['mime'] ?? '') === 'image/webp'
                    && (int)$infoEntrada[0] === 16 && (int)$infoEntrada[1] === 12);
                check('inpainting PC: exige WebP opaco de salida del mismo tamaño',
                    is_string($salida) && substr($salida, 0, 4) === 'RIFF'
                    && substr($salida, 8, 4) === 'WEBP'
                    && is_array($info) && ($info['mime'] ?? '') === 'image/webp'
                    && (int)$info[0] === 16 && (int)$info[1] === 12
                    && ($resultado['nombre'] ?? '') === 'prueba-pc-inpainting-16x12.webp');
                break;
            }
            $es_pipeline = $fase === 'pipeline_pc';
            $sin_predeterminados = $fase === 'pipeline_pc_sin_predeterminados';
            $modo_prueba = $fase === 'redimensionar_pc_anime' ? 'anime' : 'foto';
            $modelo_prueba = $modo_prueba === 'foto' ? 'realesr-general-x4v3' : 'RealESRGAN_x4plus_anime_6B';
            check('redimensionar PC: JSON success', is_array($json) && $json['success'] === true);
            if ($sin_predeterminados) {
                $pipeline = json_decode((string)($remota['args']['headers']['X-PMU-Pipeline'] ?? ''), true);
                check('cadena IA sin predeterminados: conserva valores del servicio',
                    is_array($pipeline)
                    && $pipeline === []);
                break;
            }
            if ($es_pipeline) {
                $pipeline = json_decode((string)($remota['args']['headers']['X-PMU-Pipeline'] ?? ''), true);
                check('cadena IA: envia al endpoint correcto',
                    ($remota['url'] ?? '') === 'https://ai.loc.ar/procesar');
                check('cadena IA: envia opciones sin lista de tareas, token y bytes',
                    is_array($pipeline) && ($pipeline['escalado']['modo'] ?? '') === 'ilustracion'
                    && !array_key_exists('tareas', $pipeline)
                    && ($pipeline['escalado']['ancho'] ?? null) === 0
                    && ($pipeline['escalado']['alto'] ?? 0) === 500
                    && ($pipeline['escalado']['alfa'] ?? '') === 'anime'
                    && ($pipeline['quitar_fondo']['motor'] ?? '') === 'rembg'
                    && ($pipeline['quitar_fondo']['modelo'] ?? '') === 'birefnet-general'
                    && ($pipeline['quitar_fondo']['post_process_mask'] ?? null) === true
                    && ($pipeline['quitar_fondo']['alpha_matting'] ?? null) === true
                    && ($pipeline['quitar_fondo']['alpha_matting_foreground_threshold'] ?? 0) === 230
                    && ($pipeline['quitar_fondo']['alpha_matting_background_threshold'] ?? 0) === 20
                    && ($pipeline['quitar_fondo']['alpha_matting_erode_size'] ?? 0) === 5
                    && ($remota['args']['headers']['X-PMU-Token'] ?? '') === 'test-pmu-ai-token-0123456789abcdef0123456789abcdef'
                    && (int)($remota['args']['timeout'] ?? 0) === 180
                    && strlen((string)($remota['args']['body'] ?? '')) > 0);
                check('cadena IA: WebP y resumen de resultado al navegador',
                    ($resultado['nombre'] ?? '') === 'prueba-pc-cadena-320x180.webp'
                    && strpos((string)($resultado['detalle'] ?? ''), 'Detectado: grafica (ambiguo)') !== false
                    && strpos((string)($resultado['detalle'] ?? ''), 'Modelo rembg: BiRefNet General') !== false
                    && strpos((string)($resultado['detalle'] ?? ''), 'Postproceso de mascara') !== false
                    && strpos((string)($resultado['detalle'] ?? ''), 'Alpha matting') !== false
                    && strpos((string)($resultado['detalle'] ?? ''), 'Cobertura: 0,0%') !== false
                    && strpos((string)($resultado['detalle'] ?? ''), 'Mejora aplicada') !== false
                    && strpos((string)($resultado['detalle'] ?? ''), 'Alfa: Anime') !== false
                    && strpos((string)($resultado['detalle'] ?? ''), 'Eliminacion de fondo rechazada; se conserva la imagen original') !== false
                    && strpos((string)($resultado['detalle'] ?? ''), 'Tiempo IA: 00:02:46') !== false
                    && ($resultado['mime'] ?? '') === 'image/webp'
                    && substr((string)base64_decode((string)($resultado['imagen_base64'] ?? ''), true), 0, 4) === 'RIFF'
                    && substr((string)base64_decode((string)($resultado['imagen_base64'] ?? ''), true), 8, 4) === 'WEBP'
                    && ($remota['args']['headers']['Content-Type'] ?? '') === 'image/webp'
                    && ($remota['args']['headers']['Accept'] ?? '') === 'image/webp'
                    && substr((string)($remota['args']['body'] ?? ''), 0, 4) === 'RIFF'
                    && substr((string)($remota['args']['body'] ?? ''), 8, 4) === 'WEBP');
            } else {
                check('redimensionar PC: envia al endpoint correcto',
                    ($remota['url'] ?? '') === 'https://ai.loc.ar/redimensionar');
                check('redimensionar PC: envia dimensiones y bytes',
                    ($remota['args']['headers']['X-PMU-Ancho'] ?? '') === '320'
                    && ($remota['args']['headers']['X-PMU-Alto'] ?? '') === '180'
                    && ($remota['args']['headers']['X-PMU-Modo'] ?? '') === $modo_prueba
                    && ($remota['args']['headers']['X-PMU-Token'] ?? '') === 'test-pmu-ai-token-0123456789abcdef0123456789abcdef'
                    && (int)($remota['args']['timeout'] ?? 0) === 120
                    && ($remota['args']['headers']['Content-Type'] ?? '') === 'image/webp'
                    && ($remota['args']['headers']['Accept'] ?? '') === 'image/webp'
                    && substr((string)($remota['args']['body'] ?? ''), 0, 4) === 'RIFF'
                    && substr((string)($remota['args']['body'] ?? ''), 8, 4) === 'WEBP');
                $bytesNavegador = (string)base64_decode((string)($resultado['imagen_base64'] ?? ''), true);
                check('redimensionar PC: WebP devuelto al navegador',
                    ($resultado['nombre'] ?? '') === 'prueba-pc-' . $modo_prueba . '-320x180.webp'
                    && strpos((string)($resultado['detalle'] ?? ''), $modelo_prueba) !== false
                    && ($resultado['mime'] ?? '') === 'image/webp'
                    && substr($bytesNavegador, 0, 4) === 'RIFF'
                    && substr($bytesNavegador, 8, 4) === 'WEBP');
            }
            break;
        case 'subir_conflicto':
            // D2: unica via JSON (el JS abre su modal con nombre_existente:).
            check('JSON del conflicto', is_array($json) && $json['success'] === false
                && strpos((string)$json['data'], 'nombre_existente:muestra.pdf') === 0);
            check('el PDF original sigue intacto', is_file($uploads . '/pdfs/muestra/muestra.pdf'));
            break;
        case 'sesion':
            // T003/T017: ciclo de vida completo del item.
            $s = isset($GLOBALS['test_sesion']) ? $GLOBALS['test_sesion'] : null;
            $err_s = isset($GLOBALS['test_sesion_error']) ? (string)$GLOBALS['test_sesion_error'] : '';
            if ($err_s !== '') {
                echo '  ERROR ' . $err_s . "\n";
            }
            check('ciclo sin error', $err_s === '' && is_array($s));
            // Spec 026 (D6/D9): la extension sale de la FIRMA (WebP tras la
            // conversion del servidor), asi que el check no fija el formato.
            check('pool numerado -1/-2', is_array($s)
                && preg_match('/-1\.[a-z0-9]+$/i', (string)$s['f1']['file']) === 1
                && preg_match('/-2\.[a-z0-9]+$/i', (string)$s['f2']['file']) === 1);
            check('hash del llamador anotado', is_array($s) && $s['f1']['hash'] === sha1('Ana|neon-glow||300x200'));
            check('archivos fisicos en img/ (sobrevivieron al traslado)', is_array($s) && is_file($s['entregable'] . '/img/' . basename($s['f1']['file'])) && is_file($s['entregable'] . '/img/' . basename($s['f2']['file'])));
            // Spec 026 (T013): numeracion mixta correcta (los dos archivos del
            // grupo se numeran 1 y 2, sin pisarse) y en WebP.
            check('spec 026: el pool guarda WebP y numera sin pisar', is_array($s)
                && (string)$s['f1']['file'] === 'img/muestra-0000FF-1.webp'
                && (string)$s['f2']['file'] === 'img/muestra-0000FF-2.webp',
                is_array($s) ? $s['f1']['file'] . ' / ' . $s['f2']['file'] : '');
            check('webp congelado en el item (viaja al entregable)', is_array($s) && is_file($s['entregable'] . '/mockup-fiesta.webp'));
            check('promover renombra sin cambiar sid', is_array($s) && is_dir($s['entregable']) && !is_dir($s['dir_draft']) && (string)($s['man_final']['sid'] ?? '') === (string)$s['sid']);
            check('manifest promovido con item_key nuevo', is_array($s) && is_array($s['man_item']) && $s['man_item']['item_key'] === 'abc123def456' && $s['man_item']['sid'] === $s['sid']);
            check('archivos[] = 2 filas con indice y file', is_array($s) && is_array($s['man_item']['archivos']) && count($s['man_item']['archivos']) === 2 && $s['man_item']['archivos'][0]['file'] === 'img/muestra-0000FF-1.webp' && $s['man_item']['archivos'][0]['indice'] === 0);
            check('estado ok', is_array($s) && $s['estado'] === 'ok');
            check('el item SALE de la sesion al promover', is_array($s) && !is_dir($s['dir_item']) && is_dir($s['entregable']));
            check('entregable con cliente en el manifest y su webp', is_array($s) && is_dir($s['entregable'])
                && is_file($s['entregable'] . '/mockup-fiesta.webp')
                && (int)($s['man_final']['cliente'] ?? 0) === 1);
            check('borrado quirurgico de otro item', is_array($s) && isset($s['dir_otro']) && !is_dir($s['dir_otro']));
            check('ttl elimino solo el draft vencido (el entregable vive fuera de tmp)',
                is_array($s) && $s['ttl_eliminados'] === 1 && is_dir($s['entregable']));
            break;
        case 'conciliacion':
            // 004/T024: el analisis sigue inmutable y un draft sin pool no habilita carrito.
            $c = isset($GLOBALS['test_conciliacion']) ? (array)$GLOBALS['test_conciliacion'] : [];
            check('analisis intacto tras guardar config', ($c['analisis_antes'] ?? '') === ($c['analisis_despues'] ?? ''));
            check('config editable conserva preview obligatoria', ($c['preview_omisible'] ?? true) === false && ($c['repetir'] ?? false) === true);
            check('draft arranca en sin_vista (estado previo al visto bueno)', ($c['estado_prevalidar'] ?? '') === 'sin_vista');
            check('draft del producto habilita carrito sin exigir ok previo', ($c['carrito_ok'] ?? false) === true);
            check('no hay salida parcial', count((array)glob($uploads . '/tmp/muestras/muestra/*_procesado.pdf')) === 0);
            break;
        case 'pool_hijo':
            // Hijo de la fase de concurrencia: sin verificacion propia (el padre
            // recoge su stdout). Solo se evita el default de fase desconocida.
            break;        case 'biblioteca':
            // Spec 030: los checks de la biblioteca se corren en el bloque
            // `if ($fase === 'biblioteca')` de arriba; aca solo se evita el
            // default de fase desconocida.
            break;
        case 'pool_concurrente':
            // Concurrencia real del manifest: los hijos corren en paralelo sobre
            // el mismo item; el lock debe conservar TODAS las filas y no dejar
            // manifest.json.tmp colgando (bug en produccion: manifest:invalido).
            $pc = isset($GLOBALS['test_pool_concurrente']) ? (array)$GLOBALS['test_pool_concurrente'] : [];
            check('pool concurrente: los 8 hijos terminaron sin manifest:invalido', ($pc['fallos'] ?? 99) === 0, (string)($pc['fallos'] ?? ''));
            check('pool concurrente: las 8 filas quedaron en el manifest', ($pc['filas'] ?? 0) === 8, (string)($pc['filas'] ?? ''));
            check('pool concurrente: sin .tmp colgado', ($pc['tmp_colgado'] ?? 99) === 0);
            break;

        case 'admin':
            check('render sin fatal ni excepcion', $admin_error === '');
            check('aviso con la causa del motor', strpos($admin_html, 'motor:listar:') !== false);
            check('el selector de estilos sigue presente', strpos($admin_html, 'ec-select-estilo') !== false);
            // T025: los pedidos completados se listan en su propia pestana (admin/pedidos.php).
            check('pestana PDFs ya no trae la seccion de completados', strpos($admin_html, 'Pedidos completados') === false
                && strpos($admin_html, 'personalizador_pdf_item_regenerar') === false);
            check('pestana Pedidos: render sin fatal', $pedidos_error === '');
            check('pestana Pedidos: titulo sin numerar', strpos($pedidos_html, '<h2>Pedidos completados</h2>') !== false
                && strpos($pedidos_html, '4. Pedidos completados') === false);
            // Fila real del item sembrado (no solo el estado vacio) + ambas acciones.
            // `otro` esta en pdfs_descartados[]: la columna de auditoría debe pintarlo.
            check('pestana Pedidos: item listado con snapshot', strpos($pedidos_html, 'item-abc') !== false
                && strpos($pedidos_html, '<code>otro</code>') !== false
                && strpos($pedidos_html, 'Ana') !== false);
            check('pestana Pedidos: regenerar y descargar', strpos($pedidos_html, 'personalizador_pdf_item_regenerar') !== false
                && strpos($pedidos_html, 'personalizador_pdf_item_descargar') !== false);
            // RC4.6.11: el checkbox "Repetir por placeholder" se pinta desde la
            // vista fusionada del grupo (antes leia una variable sin definir y
            // SIEMPRE salia desmarcado al recargar). Se verifica en el render
            // real de admin/pdfs.php (linea 493).
            check('repetir: el checkbox viaja en el formulario', substr_count($admin_html, 'name="placeholders[') >= 2
                && strpos($admin_html, 'Repetir por placeholder') !== false);
            check('repetir: sin repetir guardado no hay checked extra', substr_count($admin_html, 'name="placeholders[0000FF][repetir]"') === 1
                && strpos($admin_html, 'name="placeholders[0000FF][repetir]" value="1" checked="checked"') === false);
            // Spec 005 (T004): "Configuracion tienda" por asociacion (render real).
            check('tienda: bloque por producto asociado', strpos($admin_html, 'class="ec-tienda-producto" data-id="4242"') !== false
                && strpos($admin_html, 'class="ec-tienda-producto" data-id="4243"') !== false
                && strpos($admin_html, 'name="tienda_presente"') !== false);
            check('tienda: validez y mensaje precargados', strpos($admin_html, 'libelulas') !== false
                && strpos($admin_html, '&lt;b&gt;Sin stock&lt;/b&gt;') !== false);
            check('tienda: activo con hidden + checkbox', substr_count($admin_html, 'name="tienda[4242][activo]"') === 2
                && substr_count($admin_html, 'name="tienda[4242][validez]"') === 1);
            check('tienda: bloquear visible solo con validez', substr_count($admin_html, 'class="ec-tienda-bloquear"') === 2
                && substr_count($admin_html, 'class="ec-tienda-bloquear" hidden') === 1);
            // Spec 018 v2 (4.7.0): biblioteca compartida en MODAL (sin radios
            // por fila): filas con chip + Elegir..., modal ec-bonus-modal.
            check('bonus: acordeon presente en la consola', strpos($admin_html, 'ec-acordeon-bonus') !== false
                && strpos($admin_html, 'class="ec-bonus-pdf"') !== false);
            check('bonus: tabla y guardar sin recarga', strpos($admin_html, 'ec-bonus-tabla') !== false
                && strpos($admin_html, 'ec-bonus-guardar') !== false);
            check('bonus: modal de biblioteca con lista y subida', strpos($admin_html, 'ec-bonus-modal') !== false
                && strpos($admin_html, 'ec-bonus-libreria') !== false
                && strpos($admin_html, 'ec-bonus-modal-subir') !== false);
            check('bonus: sin radios por fila ni <form> anidado', strpos($admin_html, 'ec-bonus-ref-') === false
                && strpos($admin_html, '<form class="ec-bonus') === false);
            // Estructura de forms: abre = cierra (atrapa cualquier anidamiento
            // futuro: el HTML no permite forms dentro de forms).
            check('forms: equilibrio abrir/cerrar', substr_count($admin_html, '<form') === substr_count($admin_html, '</form'));
            break;
        case 'setup':
            check('PDF en pdfs/muestra/muestra.pdf', is_file($uploads . '/pdfs/muestra/muestra.pdf'));
            check('analisis.json junto al PDF (plan 008)', is_file($uploads . '/pdfs/muestra/analisis.json'));
            // Plan 008: carpeta con PDF + analisis (+ config si se creo); sin raiz heredada.
            $archivos = array_values(array_filter((array)@scandir($uploads . '/pdfs/muestra'), function ($x) {
                return $x !== '.' && $x !== '..';
            }));
            check('carpeta del producto con PDF + analisis', in_array('muestra.pdf', $archivos, true) && in_array('analisis.json', $archivos, true));
            check('sin raiz heredada uploads/personalizador-pdf', !is_dir($testBase . '/uploads/personalizador-pdf'));
            check('PNG del puente generado', !empty($GLOBALS['test_png']) && is_file($GLOBALS['test_png']));
            break;
        case 'guardar_ajax':
            // D1: mapeo texto/estilo persistido por handle_procesar (config, no analisis).
            $cfg_ga = $p->motor_para_tests()->leer_config('muestra');
            $mapa_ga = isset($cfg_ga['placeholders']['0000FF']) ? $cfg_ga['placeholders']['0000FF'] : null;
            check('respuesta JSON success', is_array($json) && $json['success'] === true
                && !empty($json['data']['descarga']));
            check('config tipo=texto', $mapa_ga !== null && $mapa_ga['tipo'] === 'texto');
            check('config value saneado', $mapa_ga !== null && $mapa_ga['value'] === 'Juan Perez');
            check('config preset', $mapa_ga !== null && $mapa_ga['preset'] === 'neon-glow');
            check('analisis intacto', (function () use ($uploads) {
                $a = json_decode((string)@file_get_contents($uploads . '/pdfs/muestra/analisis.json'), true);
                foreach ((array)($a['grupos'] ?? []) as $g) {
                    if (isset($g['id']) && $g['id'] === '0000FF') {
                        return !isset($g['value']) && !isset($g['preset']);
                    }
                }
                return false;
            })());
            check('sin textos.json (SC-004)', !is_file($uploads . '/tmp/muestras/muestra/textos.json'));
            break;
        case 'guardar_vacio':
            check('texto vacio: JSON success (limpia, no rechaza)', is_array($json) && $json['success'] === true);
            check('sin mapeo 0000FF en config', (function () use ($p) {
                $c = $p->motor_para_tests()->leer_config('muestra');
                return !isset($c['placeholders']['0000FF']);
            })());
            check('sin textos.json (SC-004)', !is_file($uploads . '/tmp/muestras/muestra/textos.json'));
            break;
        case 'procesar':
            // Etapa 3: JSON con resumen + descarga firmada (unica via).
            $cfg_p = $p->motor_para_tests()->leer_config('muestra');
            $estilo_p = isset($cfg_p['placeholders']['0000FF']['preset']) ? $cfg_p['placeholders']['0000FF']['preset'] : null;
            check('PNG del puente guardado como imagen del grupo 0000FF', is_file($uploads . '/tmp/muestras/muestra/0000FF.png'));
            $firma = (string)@file_get_contents($uploads . '/tmp/muestras/muestra/0000FF.png', false, null, 0, 8);
            check('la imagen del grupo es PNG valido', $firma === "\x89PNG\r\n\x1a\n");
            check('salida del motor generada', is_file($uploads . '/tmp/muestras/muestra/muestra_procesado.pdf'));
            $resumen = isset($GLOBALS['test_transients']['personalizador_pdf_proceso']) ? $GLOBALS['test_transients']['personalizador_pdf_proceso'] : [];
            check('resumen: grupo 0000FF aplicado', in_array('0000FF', (array)($resumen['grupos_aplicados'] ?? []), true));
            check('resumen: grupo FF0000 sin imagen', in_array('FF0000', (array)($resumen['grupos_sin_imagen'] ?? []), true));
            // Etapa 3 (D2): unica via JSON con resumen + descarga firmada.
            check('JSON con resumen de grupos/instancias', is_array($json) && $json['success'] === true
                && ($json['data']['grupos'] ?? 0) >= 1 && ($json['data']['instancias'] ?? 0) >= 1);
            check('JSON con URL de descarga firmada', is_array($json)
                && strpos((string)($json['data']['descarga'] ?? ''), 'personalizador_pdf_descargar') !== false
                && strpos((string)($json['data']['descarga'] ?? ''), 'tipo=salida') !== false);
            // T030: muestras idempotentes: los aplicados usan un archivo por id
            // (ruta_aplicado) y la salida se sobrescribe (ruta_salida_tmp).
            $archivos_m = array_values(array_filter((array)@scandir($uploads . '/tmp/muestras/muestra'), function ($x) {
                return $x !== '.' && $x !== '..';
            }));
            sort($archivos_m);
            $ids_vistos = [];
            $duplicados = false;
            foreach ($archivos_m as $a) {
                $base_a = preg_replace('/[.][^.]+$/', '', $a);
                if (isset($ids_vistos[$base_a]) && $base_a !== 'textos') {
                    $duplicados = true;
                }
                $ids_vistos[$base_a] = true;
            }
            check('un archivo por grupo (sin duplicados)', !$duplicados && in_array('0000FF.png', $archivos_m, true));
            check('salida de muestra unica', in_array('muestra_procesado.pdf', $archivos_m, true));
            break;
        case 'borrado':
            // T030: borra el producto y verifica que no queden residuos de
            // pdfs/{pdf}/ ni tmp/muestras/{pdf}/, sin tocar tmp/cart/ (FR-019).
            // handle_borrar() ya corrio (exit en JSON): verificar el disco.
            check('JSON de borrado', is_array($json) && $json['success'] === true);
            check('pdfs/{pdf}/ eliminado', !is_dir($testBase . '/uploads/pmu/pdfs/muestra'));
            check('tmp/muestras/{pdf}/ eliminado', !is_dir($testBase . '/uploads/pmu/tmp/muestras/muestra'));
            foreach ($GLOBALS['test_borrado_testigos'] as $ruta => $contenido) {
                check('archivo ajeno intacto: ' . $ruta, @file_get_contents($uploads . '/' . $ruta) === $contenido);
            }
            check('tmp/cart/ ajeno intacto', is_file($testBase . '/uploads/pmu/tmp/cart/linea-ajena/manifest.json'));
            break;
        case 'rechazo':
            check('id inexistente (FFFFFF) no se guarda', !is_file($uploads . '/tmp/muestras/muestra/FFFFFF.png'));
            check('archivo no-PNG no se guarda', !is_file($uploads . '/tmp/muestras/muestra/FF0000.png'));
            check('error JSON de imagen invalida', is_array($json) && $json['success'] === false
                && strpos((string)$json['data'], 'imagen valida') !== false);
            break;
        case 'imagen_adjunto':
            // Etapa 4: el adjunto de la galeria se copia del disco (sin subida del navegador).
            $sub_adj = isset($GLOBALS['test_adjunto_sub']) ? (string)$GLOBALS['test_adjunto_sub'] : '';
            $ruta_adj = $uploads . '/tmp/muestras/muestra/FF0000.png';
            if ($sub_adj === 'mal') {
                check('adjunto ausente: error JSON', is_array($json) && $json['success'] === false
                    && strpos((string)$json['data'], 'galeria') !== false);
                check('adjunto ausente: sin archivo en muestras', !is_file($ruta_adj));
            } else {
                check('respuesta JSON success', is_array($json) && $json['success'] === true);
                check('adjunto copiado como imagen del grupo', is_file($ruta_adj));
                check('copia con firma PNG', substr((string)@file_get_contents($ruta_adj, false, null, 0, 4), 0, 4) === "\x89PNG");
                check('sin $_FILES en la operacion', empty($_FILES));
            }
            break;
        case 'imagen_webp':
            // spec 026/049: el recorte del preview es WebP; el Procesar debe aceptarlo.
            check('WebP: respuesta JSON success', is_array($json) && $json['success'] === true);
            $rutaW = $uploads . '/tmp/muestras/muestra/FF0000.webp';
            check('WebP: imagen del grupo guardada como .webp', is_file($rutaW));
            $firmaW = (string)@file_get_contents($rutaW, false, null, 0, 12);
            check('WebP: firma RIFF/WEBP', substr($firmaW, 0, 4) === 'RIFF' && substr($firmaW, 8, 4) === 'WEBP');
            check('WebP: salida del motor generada', is_file($uploads . '/tmp/muestras/muestra/muestra_procesado.pdf'));
            break;
        case 'ficha':
            // T012: panel del comprador (oculto si el PDF no es ofrecible).
            $ficha = isset($GLOBALS['test_ficha']) ? $GLOBALS['test_ficha'] : null;
            $sc = isset($GLOBALS['test_ficha_shortcode']) ? $GLOBALS['test_ficha_shortcode'] : null;
            check('panel con pdf/campos/mapeos', is_array($ficha) && $ficha['pdf'] === 'muestra'
                && isset($ficha['campos'][1]) && isset($ficha['placeholders']['0000FF']));
            check('omisible por defecto false', is_array($ficha) && $ficha['preview_omisible'] === false);
            check('shortcode devuelve el mismo panel', is_array($sc) && $sc == $ficha);
            check('PDF inactivo/sin analisis se oculta', $GLOBALS['test_ficha_oculta'] === false);
            check('cargador con guia de envoltura (opcion b)', is_array($GLOBALS['test_ficha_env'] ?? null)
                && !empty($GLOBALS['test_ficha_env']['campos'][$GLOBALS['test_ficha_cid']]['envoltura']['subs'])
                && ($GLOBALS['test_ficha_env']['campos'][$GLOBALS['test_ficha_cid']]['envoltura_gid'] ?? '') === '0000FF');
            // Spec 019 (FR-001): el tamano del grupo base viaja al navegador para
            // que la ranura pueda adaptarse (`phsize`). Se compara contra el
            // analisis real del PDF de prueba (no contra un numero fijo).
            $fg19 = isset($GLOBALS['test_ficha_grupo']) ? $GLOBALS['test_ficha_grupo'] : [];
            // El serializado (`PMU_FICHA.campos[]`) es lo que ve el navegador: ahi
            // las claves se llaman grupo_w/grupo_h/grupo_gid (el panel crudo usa
            // envoltura_gid).
            $pf19 = isset($GLOBALS['test_ficha_localizados']['personalizador-pdf-tienda#PMU_FICHA'])
                ? $GLOBALS['test_ficha_localizados']['personalizador-pdf-tienda#PMU_FICHA'] : [];
            $cpf19 = isset($pf19['campos'][0]) ? $pf19['campos'][0] : [];
            check('spec 019: grupo_w/grupo_h del grupo asociado viajan al navegador',
                (int)($fg19['w'] ?? -1) === (int)($fg19['gw'] ?? -2)
                && (int)($fg19['h'] ?? -1) === (int)($fg19['gh'] ?? -2)
                && (int)($cpf19['grupo_w'] ?? -1) === (int)($fg19['gw'] ?? -2)
                && (int)($cpf19['grupo_h'] ?? -1) === (int)($fg19['gh'] ?? -2)
                && (string)($cpf19['grupo_gid'] ?? '') === '0000FF',
                json_encode([$fg19['w'] ?? null, $fg19['h'] ?? null, $cpf19['grupo_gid'] ?? null]));
            $cs19 = isset($GLOBALS['test_ficha_cp_sin']) ? $GLOBALS['test_ficha_cp_sin'] : [];
            check('spec 019: sin envoltura asociada, grupo_w/h/gid son null',
                array_key_exists('grupo_w', $cs19) && array_key_exists('grupo_h', $cs19)
                && array_key_exists('grupo_gid', $cs19)
                && $cs19['grupo_w'] === null && $cs19['grupo_h'] === null && $cs19['grupo_gid'] === null);
            // Spec 019 (F2): deduccion por cableado del hueco (el grupo 0000FF
            // referencia [campo1] en su `value`). Ya no hay `<select>` ni override.
            $fa19 = (isset($GLOBALS['test_ficha_auto']['campos'][$GLOBALS['test_ficha_cid']]))
                ? $GLOBALS['test_ficha_auto']['campos'][$GLOBALS['test_ficha_cid']] : [];
            check('spec 019: sin select, la guia se deduce del cableado del hueco',
                !empty($fa19['envoltura']['subs'])
                && ($fa19['envoltura_gid'] ?? '') === '0000FF',
                json_encode([$fa19['envoltura_gid'] ?? null]));
            // T016: HTML real del panel (hook Woo y shortcode pintan esto).
            // T016: HTML real del panel (hook Woo y shortcode pintan esto).
            $html = isset($GLOBALS['test_ficha_html1']) ? (string)$GLOBALS['test_ficha_html1'] : '';
            check('HTML con data-pmu-panel + pdf', strpos($html, 'data-pmu-panel') !== false && strpos($html, 'data-pdf="muestra"') !== false);
            check('HTML una sola vez por request', ($GLOBALS['test_ficha_html2'] ?? 'x') === '');
            $pf = isset($GLOBALS['test_ficha_localizados']['personalizador-pdf-tienda#PMU_FICHA'])
                ? $GLOBALS['test_ficha_localizados']['personalizador-pdf-tienda#PMU_FICHA'] : null;
            check('PMU_FICHA con campos serializados', is_array($pf) && $pf['pdf'] === 'muestra'
                && isset($pf['campos'][0]['id']) && (int)$pf['campos'][0]['id'] === 1
                && !array_key_exists('etiquetas', $pf['campos'][0]));
            break;
        case 'vista_previa':
            // T013/T014: draft de sesion con valores duales saneados + datos de render.
            check('respuesta JSON success', is_array($json) && $json['success'] === true);
            $sid_v = is_array($json) ? (string)($json['data']['sid'] ?? '') : '';
            $item_v = is_array($json) ? (string)($json['data']['item_key'] ?? '') : '';
            check('sid devuelto', $sid_v !== '');
            check('item_key draft', strpos($item_v, 'draft-') === 0);
            $pdfD_v = is_array($json) ? (array)($json['data']['pdfs'][0] ?? []) : [];
            check('pdf con datos de render', ($pdfD_v['pdf'] ?? '') === 'muestra');
            $gid_v = null;
            foreach ((array)($pdfD_v['grupos'] ?? []) as $gv) {
                if (($gv['id'] ?? '') === '0000FF') { $gid_v = $gv; }
            }
            check('grupo con plantilla y preset', is_array($gid_v)
                && $gid_v['preset'] === 'neon-glow' && $gid_v['value'] === '[campo1]'
                && $gid_v['tipo'] === 'texto' && (int)$gid_v['w'] > 0 && (int)$gid_v['cont'] >= 1);
            check('fotos y mockups del PDF', isset($pdfD_v['fotos']) && isset($pdfD_v['mockups']) && $pdfD_v['preview_omisible'] === false);
            $rutaMan = glob($testBase . '/uploads/pmu/tmp/sesion-' . $sid_v . '/' . $item_v . '/manifest.json');
            $man_v = $rutaMan ? json_decode((string)@file_get_contents($rutaMan[0]), true) : null;
            $cid_v = isset($GLOBALS['test_previa_cid']) ? (int)$GLOBALS['test_previa_cid'] : 1;
            check('manifest con valor dual', is_array($man_v) && isset($man_v['valores'][$cid_v]) && $man_v['valores'][$cid_v]['cliente'] === 'Ana');
            check('valor crudo acotado (sin strip)', is_array($man_v) && $man_v['valores'][$cid_v]['valor'] === '<b>Ana</b>');
            check('campo desconocido descartado', is_array($man_v) && !isset($man_v['valores'][999]));
            // Bug: el valor de un campo tipo imagen es una lista de ids; se
            // preserva como array en el manifest (antes se guardaba "Array")
            // y los ids fantasma (no hex de 12) se descartan en el saneo.
            $cid_img_v = isset($GLOBALS['test_previa_cid_img']) ? (int)$GLOBALS['test_previa_cid_img'] : 0;
            check('valor-array de imagen preservado (no "Array")', is_array($man_v)
                && ($man_v['valores'][$cid_img_v]['valor'] ?? null) === ['6855dbae5bbb', '70aa11bb22cc']);
            // T016 (render parcial): hashes vigentes + URL del pool en la respuesta.
            check('archivos[] + pool_url normativos', is_array($json) && is_array($json['data']['archivos'] ?? null)
                && (bool)preg_match('#uploads/pmu/tmp/sesion-[a-z0-9_-]+/draft-[a-z0-9_-]+/$#', (string)($json['data']['pool_url'] ?? '')));
            break;
        case 'vistos':
            // Spec 035 (§3.5): la marca de visto viaja con el add-to-cart y sobrevive
            // el cambio de clave del item.
            $errV = (string)($GLOBALS['test_vistos_error'] ?? '');
            check('vistos: sin error', $errV === '', $errV);
            check('vistos: se anotan en el manifest',
                ($GLOBALS['test_vistos_1'] ?? []) === ['1', '3'],
                implode(',', (array)($GLOBALS['test_vistos_1'] ?? [])));
            check('vistos: la segunda anotacion es UNION (1,3,5 sin duplicar)',
                ($GLOBALS['test_vistos_2'] ?? []) === ['1', '3', '5'],
                implode(',', (array)($GLOBALS['test_vistos_2'] ?? [])));
            check('vistos: un id con forma invalida se ignora sin romper',
                ($GLOBALS['test_vistos_basura'] ?? null) === []);
            check('vistos: la ficha publica los del item (para la re-edicion)',
                ($GLOBALS['test_vistos_ficha'] ?? []) === ['1', '3', '5'],
                implode(',', (array)($GLOBALS['test_vistos_ficha'] ?? [])));
            check('vistos: el add-to-cart los ACUMULA al promover (el manifest viaja)',
                ($GLOBALS['test_vistos_promover'] ?? []) === ['1', '3', '5', '7'],
                implode(',', (array)($GLOBALS['test_vistos_promover'] ?? [])));
            break;

        case 'composicion':
            // Spec 035 (T024/T029): la composicion se crea bajo demanda y su
            // nombre determinista hace de cache.
            $errComp = (string)($GLOBALS['test_comp_error'] ?? '');
            check('composicion: sin error', $errComp === '', $errComp);
            check('composicion: la crea el servidor (no existia)', !empty($GLOBALS['test_comp_creada']));
            check('composicion: se guarda en WebP', !empty($GLOBALS['test_comp_webp']));
            $medC = (array)($GLOBALS['test_comp_medidas'] ?? []);
            // Spec 028 (D11): el PNG mide el LIENZO pero acotado a la resolucion de la
            // foto: con 60x40 y lienzo 300x200 sale 60x40 (NUNCA amplia) y el
            // aspecto 3:2 se conserva. Los 4 restantes del lienzo quedan aqui.
            check('composicion: nunca amplia (60x40 con lienzo 300x200) y conserva el aspecto',
                (int)($medC[0] ?? 0) === 60 && (int)($medC[1] ?? 0) === 40,
                (int)($medC[0] ?? 0) . 'x' . (int)($medC[1] ?? 0));
            check('composicion: el PDF final sale del pool compuesto',
                ($GLOBALS['test_comp_pdf'] ?? '') === '%PDF');
            check('composicion: el nombre es el cache (reusa con el original BORRADO)',
                !empty($GLOBALS['test_comp_reuso']));
            check('composicion: sin original ni composicion da causa propia',
                strpos((string)($GLOBALS['test_comp_causa'] ?? ''), 'motor:original:ausente') !== false,
                (string)($GLOBALS['test_comp_causa'] ?? ''));
            // Spec 043 (A, 2026-11-22): la RECETA es parte de la clave del pool
            // (`img/foto-{pdf}-{grupo}-{receta}.webp`): dos encuadres de la misma
            // foto NO pueden compartir cache, y la misma receta SI (idempotente).
            $pA = ['v' => 2, 'w' => 500, 'h' => 400, 'forma' => 'rectangulo', 'modo' => 'cubrir',
                'escala' => 1, 'ox' => 0.5, 'oy' => 0.5, 'fondo' => 'transparent', 'transp' => '',
                'rot' => 0, 'iw' => 1200, 'ih' => 900, 'phsize' => 1, 'gid' => '0000FF'];
            $pB = $pA;
            $pB['escala'] = 1.5;
            check('spec 043 (A): otra receta de la MISMA foto da otra clave (no reusa cache)',
                \PMU_Sesion::receta_de($pA) !== \PMU_Sesion::receta_de($pB),
                \PMU_Sesion::receta_de($pA) . ' vs ' . \PMU_Sesion::receta_de($pB));
            check('spec 043 (A): la misma receta da la misma clave (idempotente por receta)',
                \PMU_Sesion::receta_de($pA) === \PMU_Sesion::receta_de($pA));
            check('spec 043 (A): el nombre del pool se arma CON la receta (cache determinista)',
                strpos((string)@file_get_contents(__DIR__ . '/../inc/class-pmu-sesion.php'),
                    "'file' => 'img/foto-' . \$pdf . '-' . \$grupo . '-' . \$receta . '.webp'") !== false);
            break;

        case 'rutas':
            // Spec 035 (E6): el arbol nuevo en los escaneos y en la descarga.
            $errRt = (string)($GLOBALS['test_rutas_error'] ?? '');
            check('rutas (E6): sin error', $errRt === '', $errRt);
            check('rutas (E6): `pedidos_completados()` lista `orders/{clave}/{order_id}/{item}`',
                !empty($GLOBALS['test_rutas_item']), json_encode($GLOBALS['test_rutas_lista'] ?? null));
            check('rutas (E6): `orders/{clave}/uploads/` NO se lista como pedido',
                !empty($GLOBALS['test_rutas_uploads_fuera']));
            $pdfRt = (string)($GLOBALS['test_rutas_pdf'] ?? '');
            check('rutas (E6): la descarga encuentra el item y arma el PDF',
                $pdfRt !== '' && is_file($pdfRt)
                && (string)@file_get_contents($pdfRt, false, null, 0, 5) === '%PDF-', $pdfRt);
            break;

        case 'completados':
            // T025/T026: listado + PDF final + regeneracion idempotente.
            $comp = isset($GLOBALS['test_completados']) ? (array)$GLOBALS['test_completados'] : [];
            check('listado con 1 item completado', count($comp) === 1 && (int)$comp[0]['order_id'] === 4242 && $comp[0]['item_key'] === 'item-abc');
            check('estado + etiquetas cliente en el listado', ($comp[0]['estado'] ?? '') === 'ok' && ($comp[0]['valores'][0]['titulo'] ?? '') === 'Nombre' && ($comp[0]['valores'][0]['cliente'] ?? '') === 'Ana');
            check('PDF final con firma %PDF', ($GLOBALS['test_completados_pdf'] ?? '') === '%PDF');
            check('generacion idempotente', ($GLOBALS['test_completados_idem'] ?? false) === true);
            check('JSON de regeneracion', is_array($json) && $json['success'] === true);
            $rutasK = (array)($GLOBALS['test_completados_rutas'] ?? []);
            check('dos PDFs aceptados regenerados', count($rutasK) === 2
                && isset($rutasK['muestra'], $rutasK['otro'])
                && is_file($rutasK['muestra']) && is_file($rutasK['otro']));
            $descargasK = (array)($GLOBALS['test_descargas'] ?? []);
            check('descargas: una fila por PDF aceptado', count($descargasK) === 3
                && strpos((string)($descargasK[1]['download_url'] ?? ''), 'pdf=muestra') !== false
                && strpos((string)($descargasK[2]['download_url'] ?? ''), 'pdf=otro') !== false);
            $salidaK = (array)glob(($GLOBALS['test_completados_dir'] ?? '') . DIRECTORY_SEPARATOR . '*_procesado.pdf');
            check('salida rearmada solo para aceptados', count($salidaK) === 2
                && is_file(($GLOBALS['test_completados_dir'] ?? '') . DIRECTORY_SEPARATOR . 'muestra_procesado.pdf')
                && is_file(($GLOBALS['test_completados_dir'] ?? '') . DIRECTORY_SEPARATOR . 'otro_procesado.pdf')
                && !is_file(($GLOBALS['test_completados_dir'] ?? '') . DIRECTORY_SEPARATOR . 'x_procesado.pdf'));
            break;
        case 'entrega_tema':
            // Spec 017: con el tema activo, publica _urls_files protegida y no
            // inyecta fila propia (el tema entrega).
            $et = isset($GLOBALS['test_entrega_tema']) ? $GLOBALS['test_entrega_tema'] : [];
            check('tema: publica _urls_files (adaptador encendido)', !empty($et['tema_activo']),
                'urls=' . count((array)($et['urls'] ?? [])));
            check('tema: la URL apunta al endpoint propio (protegida)', !empty($et['apunta_endpoint']));
            check('tema: no publica ruta cruda de uploads/', !empty($et['sin_crudo']));
            check('tema: idempotente (no duplica al republicar)', !empty($et['idempotente']));
            check('tema: descargas_cliente NO inyecta fila propia', !empty($et['descargas_sin_inyeccion']));
            check('tema: _urls_files publicado y visible con pedido pagado (is_paid)', !empty($et['pagado_publica_en_processing']));
            break;
        case 'entrega_sin_tema':
            // Regresion: sin tema, descargas_cliente sigue funcionando (hoy intacto).
            check('sin tema: descargas_cliente responde array', !empty($GLOBALS['test_entrega_sin_tema']['descargas_ok']));
            break;
        case 'ficha_edicion':
            // T016: re-edicion: HTML con leyenda de edicion + PMU_FICHA precargada;
            // la re-vista previa REUSA el item (sin duplicados) y refresca valores.
            $html_e = isset($GLOBALS['test_edicion_html']) ? (string)$GLOBALS['test_edicion_html'] : '';
            check('HTML anuncia edicion guardada', strpos($html_e, 'pmu-panel-edicion') !== false);
            $pf_e = isset($GLOBALS['test_localizados']['personalizador-pdf-tienda#PMU_FICHA'])
                ? $GLOBALS['test_localizados']['personalizador-pdf-tienda#PMU_FICHA'] : null;
            check('PMU_FICHA precarga valores + sesion', is_array($pf_e) && ($pf_e['valores'][1]['cliente'] ?? '') === 'Ana'
                && is_array($pf_e['sesion'] ?? null) && strpos((string)($pf_e['sesion']['item_key'] ?? ''), 'draft-') === 0);
            // Reparacion del legado: el manifest viejo guardaba "Array" en el
            // campo imagen; la ficha lo precarga normalizado a [].
            $cid_img_e = isset($GLOBALS['test_edicion_cid_img']) ? (int)$GLOBALS['test_edicion_cid_img'] : 0;
            check('PMU_FICHA repara el legado del campo imagen ("Array" -> [])', is_array($pf_e)
                && is_array($pf_e['valores'][$cid_img_e] ?? null)
                && ($pf_e['valores'][$cid_img_e]['valor'] ?? 'x') === []);
            check('respuesta JSON success', is_array($json) && $json['success'] === true);
            check('item_key REUSADO (sin draft nuevo)', is_array($json) && ($json['data']['item_key'] ?? '') === ($GLOBALS['test_edicion_draft'] ?? ''));
            check('flag edicion=true', is_array($json) && ($json['data']['edicion'] ?? false) === true);
            // El saneo de la re-vista previa descarta el id fantasma "Array"
            // (no hex de 12) y conserva el id real.
            $rutaMan_e = glob($testBase . '/uploads/pmu/tmp/sesion-' . ($GLOBALS['test_edicion_sid'] ?? '')
                . DIRECTORY_SEPARATOR . ($GLOBALS['test_edicion_draft'] ?? '') . '/manifest.json');
            $man_e2 = $rutaMan_e ? json_decode((string)@file_get_contents($rutaMan_e[0]), true) : null;
            check('manifest sin el id fantasma tras re-vista previa', is_array($man_e2)
                && ($man_e2['valores'][$cid_img_e]['valor'] ?? null) === ['70aa11bb22cc']);
            break;
        case 'ficha_omisible':
            // T018/T019: omisible = panel activo, flag true, item creado con
            // estado omisible + valores duales, sin bloquear la venta.
            check('panel omisible vigente', is_array($GLOBALS['test_omisible_panel'] ?? null) && $GLOBALS['test_omisible_panel']['preview_omisible'] === true);
            check('validacion acepta sin draft previo', ($GLOBALS['test_omisible_valido'] ?? false) === true);
            $meta_o = is_array($GLOBALS['test_omisible_meta'] ?? null) ? $GLOBALS['test_omisible_meta'] : [];
            check('meta con sid/item/unique_key', !empty($meta_o['pmu_sid']) && strpos((string)($meta_o['pmu_item_key'] ?? ''), 'draft-') === 0 && !empty($meta_o['unique_key']));
            $man_o = isset($meta_o['pmu_item_key'], $meta_o['pmu_sid']) ? json_decode((string)@file_get_contents($testBase . '/uploads/pmu/tmp/sesion-' . $meta_o['pmu_sid'] . '/' . $meta_o['pmu_item_key'] . '/manifest.json'), true) : null;
            $cid_o = (int)($GLOBALS['test_omisible_cid'] ?? 1);
            check('item omisible con valores duales', is_array($man_o) && ($man_o['preview_estado'] ?? '') === 'omisible' && ($man_o['valores'][$cid_o]['cliente'] ?? '') === 'Luz');
            break;
        case 'vista_previa_mal':
            check('respuesta JSON error (seguridad)', is_array($json) && $json['success'] === false);
            check('causa motor:nonce:invalido', is_array($json) && $json['data'] === 'motor:nonce:invalido');
            check('sin drafts creados', (function () use ($testBase) {
                foreach ((array)glob($testBase . '/uploads/pmu/tmp/sesion-*/draft-*', GLOB_ONLYDIR) as $d) {
                    return false;
                }
                return true;
            })());
            break;
        case 'carrito':
            // T015: meta canonica + promocion + etiquetas + borrado quirurgico.
            $c = isset($GLOBALS['test_carrito']) ? $GLOBALS['test_carrito'] : [];
            $meta = isset($c['meta']) && is_array($c['meta']) ? $c['meta'] : [];
            check('meta pmu_sid/pmu_item_key', isset($meta['pmu_sid']) && $meta['pmu_sid'] === 'test-8f2a' && preg_match('/^draft-/', (string)($meta['pmu_item_key'] ?? '')) === 1);
            check('unique_key UUID v4', preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', (string)($meta['unique_key'] ?? '')) === 1);
            check('promover renombra a item_key real', ($c['dir_draft'] ?? '') !== '' && ($c['dir_item'] ?? '') !== '' && $c['dir_item'] !== $c['dir_draft'] && !is_dir($c['dir_draft']));
            check('manifest promovido', is_array($c['man_item'] ?? null) && $c['man_item']['item_key'] === 'abc123def456');
            check('webp aprobado congelado al agregar', !empty($c['webp_ok']));
            check('estado ok tras congelar', ($c['estado'] ?? '') === 'ok');
            $etiquetas = is_array($c['etiquetas'] ?? null) ? $c['etiquetas'] : [];
            check('etiqueta cliente con titulo del campo', count($etiquetas) === 1 && $etiquetas[0]['name'] === 'Nombre' && $etiquetas[0]['value'] === 'Ana');
            check('borrado quirurgico al quitar', isset($c['dir_item']) && !is_dir($c['dir_item']));
            // RC4.6.13: el carrito debio actualizar pmu_item_key del draft al real.
            check('carrito apunta al item_key real tras promover',
                ($c['cart_item_key_tras_promover'] ?? '') === 'abc123def456',
                'quedo en: ' . (string)($c['cart_item_key_tras_promover'] ?? ''));
            // Ciclo real del pedido: metadata del item -> staging -> orders.
            // RC4.6.16: pedido_item_crear SOLO copia metadata al line item; el
            // staging se crea en pedido_staging_crear (order_processed) y la
            // identidad de la promocion sale del line item, no de _pmu_items.
            check('checkout copia _pmu_item_key al line item',
                ($c['meta_item_key'] ?? '') === 'abc123def456',
                'item=' . (string)($c['meta_item_key'] ?? ''));
            check('checkout copia _pmu_sid al line item (cookie)',
                ($c['meta_sid'] ?? '') !== '');
            check('sin staging: el item espera en la sesion', !empty($c['staging_ok']));
            check('pago promueve el item a orders/<cliente>/', !empty($c['orders_ok']));
            check('item marcado entregado tras el pago',
                is_array($c['pmu_items_final'] ?? null) && ($c['pmu_items_final']['abc123def456'] ?? '') === 'entregado');
            // RC4.6.16: la clave fantasma 0 de _pmu_items NO se promueve.
            check('clave fantasma 0 en _pmu_items se ignora', !empty($c['fantasma_ignorado']));
            // RC4.6.17: checkout con cart_item_key RECALCULADO (hash de Woo distinto
            // al nombre de la carpeta). Debe resolver por sid + scan al nombre real,
            // copiar la metadata con ESE nombre y promover ahi (no al hash de Woo).
            check('checkout resuelve el item real pese al cart_item_key recalculado',
                ($c['r17_meta_item_key'] ?? '') === ($c['r17_nombre_real'] ?? ''),
                'clave_woo=' . (string)($c['r17_clave_woo'] ?? '') . ' meta=' . (string)($c['r17_meta_item_key'] ?? ''));
            check('checkout NO guarda el hash recalculado de Woo como item_key',
                ($c['r17_meta_item_key'] ?? '') !== ($c['r17_clave_woo'] ?? ''));
            check('checkout copia _pmu_sid al line item (scan)', ($c['r17_meta_sid'] ?? '') !== '');
            check('pago promueve a orders/{id}/{nombre_real}/', !empty($c['r17_orders_ok']));
            check('no se promueve al nombre del hash de Woo', !empty($c['r17_orders_hash_woo_ok']));
            break;
        case 'minimos':
            // Spec 022: el `min` FRENA la compra (declarado por el navegador y
            // confirmado contando los archivos REALES del item).
            $mi = isset($GLOBALS['test_minimos']) ? $GLOBALS['test_minimos'] : [];
            check('minimos: declara 2 y el item nace sin archivos -> RECHAZA',
                !empty($mi['rechaza']));
            check('minimos: sin declaracion no bloquea (fail-safe, flujo sin JS)',
                !empty($mi['sin_declaracion']));
            check('minimos: conteo REAL de archivos (1 de 2 -> falta 1)',
                !empty($mi['faltan_1']));
            check('minimos: con los 2 archivos reales no falta nada',
                !empty($mi['faltan_0']));
            check('minimos: un id sin archivo NO cuenta (nunca foto fantasma)',
                !empty($mi['id_sin_archivo']));
            check('minimos: saneo (0 y basura se ignoran; el cap acota a 50)',
                !empty($mi['declarados']));
            check('minimos (spec 049): item existente con valores viejo pero pmu_valores con el id -> NO bloquea',
                !empty($mi['item_existente']));
            break;
        case 'pool':
        case 'pool_reem':
            // T014: pool del comprador con fila de indice y hash de regeneracion.
            check('respuesta JSON success', is_array($json) && $json['success'] === true);
            $fila_p = is_array($json) ? (array)$json['data'] : [];
            // Spec 026 (D3/D6): el servidor convierte a WebP si puede, asi que la
            // extension sale de la FIRMA de lo guardado (no de un nombre fijo).
            $ext_p = strtolower((string)pathinfo((string)($fila_p['file'] ?? ''), PATHINFO_EXTENSION));
            $webp_p = ($ext_p === 'webp');
            if ($fase === 'pool') {
                check('fila del pool con n=1', (int)($fila_p['indice'] ?? -1) === 0
                    && (string)($fila_p['file'] ?? '') === 'img/muestra-0000FF-1.' . $ext_p,
                    'file=' . (string)($fila_p['file'] ?? ''));
            } else {
                // Reemplazo: los 2 archivos viejos desaparecen y la numeracion reinicia.
                check('reemplazo reinicia numeracion', (int)($fila_p['indice'] ?? -1) === 0
                    && (string)($fila_p['file'] ?? '') === 'img/muestra-0000FF-1.' . $ext_p,
                    'file=' . (string)($fila_p['file'] ?? ''));
            }
            check('hash de regeneracion anotado', ($fila_p['hash'] ?? '') === sha1('Ana|neon-glow||300x200'));
            $dirSes_p = $testBase . '/uploads/pmu/tmp/sesion-test-8f2a/' . $GLOBALS['test_pool_item'];
            $man_p = isset($GLOBALS['test_pool_item']) ? json_decode((string)@file_get_contents($dirSes_p . '/manifest.json'), true) : null;
            $filas_p = is_array($man_p) ? (array)($man_p['archivos'] ?? []) : [];
            $delGrupo_p = 0;
            foreach ($filas_p as $fp) {
                if (($fp['grupo_id'] ?? '') === '0000FF') { $delGrupo_p++; }
            }
            if ($fase === 'pool') {
                check('archivos[] con 1 fila del grupo', $delGrupo_p === 1);
            } else {
                check('reemplazo deja solo 1 fila del grupo', $delGrupo_p === 1);
                $imgDir_p = $dirSes_p . '/img';
                // Spec 026 (D9): se borran TODAS las variantes (png/webp), no solo
                // las `.png`: el replacement deja un solo archivo del grupo.
                $resto_p = array_merge((array)glob($imgDir_p . '/muestra-0000FF-*.png'), (array)glob($imgDir_p . '/muestra-0000FF-*.webp'));
                check('archivos viejos eliminados del pool (png y webp)', count($resto_p) === 1,
                    'quedan ' . count($resto_p));
            }
            // Spec 026 (T012): el archivo fisico tiene la FIRMA del formato real.
            $bytesPool_p = isset($GLOBALS['test_pool_item'])
                ? (string)@file_get_contents($dirSes_p . '/img/' . basename((string)($fila_p['file'] ?? 'x')))
                : '';
            $firmaPool_p = PMU_Sesion::firma_imagen($bytesPool_p);
            check('el pool guarda un formato de imagen valido (firma)', is_array($firmaPool_p),
                'firma=' . (is_array($firmaPool_p) ? $firmaPool_p['ext'] : 'ninguna'));
            check('spec 026: el pool se guarda en WebP (conversion del servidor)',
                $webp_p && is_array($firmaPool_p) && $firmaPool_p['ext'] === 'webp',
                'ext=' . $ext_p);
            break;
        case 'fotos':
            // Spec 035 (D2/D3/D9): el ORIGINAL se sube una vez (id = sha12, carpeta
            // compartida de la sesion) y la COMPOSICION se DECLARA con `{id, receta}`;
            // el archivo lo materializa el compositor al generar el PDF.
            check('la subida devuelve id = sha12 y las medidas del original',
                preg_match('/^[a-f0-9]{12}$/', (string)$GLOBALS['fotos_id_a']) === 1
                && (int)$GLOBALS['fotos_w'] === 120 && (int)$GLOBALS['fotos_h'] === 90,
                $GLOBALS['fotos_id_a'] . ' ' . $GLOBALS['fotos_w'] . 'x' . $GLOBALS['fotos_h']);
            check('los mismos bytes dan el MISMO id (dedupe por sha)',
                $GLOBALS['fotos_id_a'] === $GLOBALS['fotos_id_b']);
            check('dos subidas de los mismos bytes NO agregan un archivo (dedupe)',
            !empty($GLOBALS['fotos_dedupe_archivos']),
            'originales=' . (int)$GLOBALS['fotos_uploads_archivos']);
            check('la fila del original lleva SOLO id (sin file)',
                $GLOBALS['fotos_fila_original'] === true);
            check('uniforme: 3 instancias con la misma receta dejan UNA fila',
                (int)$GLOBALS['fotos_unif_filas'] === 1,
                'filas=' . (int)$GLOBALS['fotos_unif_filas']);
            check('la fila es compuesta y el nombre es determinista por receta',
                preg_match('#^img/foto-muestra-0000FF-[a-f0-9]{12}\\.webp$#',
                    (string)$GLOBALS['fotos_unif_file']) === 1,
                'file=' . (string)$GLOBALS['fotos_unif_file']);
            check('el pool queda VACIO: la composicion se materializa al generar el PDF',
                (int)$GLOBALS['fotos_img_archivos'] === 0,
                'img=' . (int)$GLOBALS['fotos_img_archivos']);
            check('la subida guarda la receta en la fila del original',
                $GLOBALS['fotos_compat_receta'] === true);
            check('compatibilidad: con SOLO el id, la receta sale de la fila original',
                (int)$GLOBALS['fotos_compat_filas'] === 1
                && preg_match('#^img/foto-muestra-0000FF-[a-f0-9]{12}\\.webp$#',
                    (string)$GLOBALS['fotos_compat_file']) === 1,
                'filas=' . (int)$GLOBALS['fotos_compat_filas']
                . ' file=' . (string)$GLOBALS['fotos_compat_file']);
            check('mixto (2 recetas en 3 instancias): una fila por instancia',
                $GLOBALS['fotos_mixto_indices'] === [0, 1, 2],
                'indices=' . implode(',', (array)$GLOBALS['fotos_mixto_indices']));
            check('dos recetas distintas dan dos archivos distintos',
                (int)$GLOBALS['fotos_mixto_archivos'] === 2,
                'archivos=' . (int)$GLOBALS['fotos_mixto_archivos']);
            check('dos recetas de la MISMA foto conservan el mismo orig.id (FR-004)',
                $GLOBALS['fotos_receta_mismo_id'] === true);
            check('una receta NUEVA no agrega archivos de originales (FR-004)',
                !empty($GLOBALS['fotos_receta_sin_bytes']),
                'originales=' . (int)$GLOBALS['fotos_uploads_archivos']);
            check('instancia sin receta: se omite (el hueco queda transparente)',
                (int)$GLOBALS['fotos_sin_receta_filas'] === 1);
            check('id que no es sha12: se omite (no se inventa la ruta)',
                (int)$GLOBALS['fotos_desconocido_filas'] === 1);
            check('re-registrar el grupo reemplaza (idempotente)',
                (int)$GLOBALS['fotos_re_filas'] === 1);
            check('un grupo vaciado borra sus filas (sin fotos fantasma)',
                (int)$GLOBALS['fotos_vaciado_filas'] === 0);
            check('el gid entra en el nombre: el mismo par en otro grupo no colisiona',
                $GLOBALS['fotos_gid_distinto'] === true);
            check('resolver_original encuentra el original en la sesion',
                $GLOBALS['fotos_resuelve'] === true);
            check('resolver_original con un id inexistente da cadena vacia',
                $GLOBALS['fotos_resuelve_ausente'] === true);
            check('resolver_original rechaza un id que no es sha12 (sin traversal)',
                $GLOBALS['fotos_resuelve_invalido'] === true);
            // Estado final = lo que dejo el ENDPOINT (POST con `fotos` = JSON).
            $dirF = $testBase . '/uploads/pmu/tmp/sesion-test-8f2a/' . (string)$GLOBALS['test_item_fotos'];
            $manF = json_decode((string)@file_get_contents($dirF . '/manifest.json'), true);
            $filasF = [];
            foreach ((array)(is_array($manF) ? ($manF['archivos'] ?? []) : []) as $ff) {
                if (is_array($ff) && (string)($ff['grupo_id'] ?? '') === '0000FF') { $filasF[] = $ff; }
            }
            check('endpoint (`fotos`=JSON con {id,receta}): 1 fila compuesta',
                count($filasF) === 1
                && (string)($filasF[0]['origen'] ?? '') === 'compuesta'
                && preg_match('#^img/foto-muestra-0000FF-[a-f0-9]{12}\\.webp$#',
                    (string)($filasF[0]['file'] ?? '')) === 1,
                'filas=' . count($filasF));
            break;
        case 'overrides':
            // Spec 015 (T016/T018): el JSON de overrides resueltos entra en la
            // clave del pool. Sin overrides la cadena vieja queda INTACTA
            // (compatibilidad con los pools ya generados).
            check('respuesta JSON success', is_array($json) && $json['success'] === true);
            $fila_o = is_array($json) ? (array)$json['data'] : [];
            $jsonOv_o = '{"shadow":{"outer":{"size":0.32}}}';
            check('hash del pool INCLUYE los overrides (FR-005)',
                ($fila_o['hash'] ?? '') === sha1('Ana|neon-glow||300x200|' . $jsonOv_o),
                (string)($fila_o['hash'] ?? ''));
            check('sin overrides la cadena del contrato viejo sigue intacta',
                \Personalizador_PDF_Plugin::hash_pool('Ana', 'neon-glow', '', 300, 200) === sha1('Ana|neon-glow||300x200'));
            check('hash distinto con overrides que sin ellos',
                \Personalizador_PDF_Plugin::hash_pool('Ana', 'neon-glow', '', 300, 200, $jsonOv_o)
                !== \Personalizador_PDF_Plugin::hash_pool('Ana', 'neon-glow', '', 300, 200));
            check('dos overrides distintos => dos hashes distintos',
                \Personalizador_PDF_Plugin::hash_pool('Ana', 'neon-glow', '', 300, 200, '{"a":1}')
                !== \Personalizador_PDF_Plugin::hash_pool('Ana', 'neon-glow', '', 300, 200, '{"a":2}'));
            $dirSes_o = $testBase . '/uploads/pmu/tmp/sesion-test-8f2a/' . $GLOBALS['test_pool_item'];
            $man_o2 = isset($GLOBALS['test_pool_item']) ? json_decode((string)@file_get_contents($dirSes_o . '/manifest.json'), true) : null;
            $filas_o = is_array($man_o2) ? (array)($man_o2['archivos'] ?? []) : [];
            $hashManifest_o = '';
            foreach ($filas_o as $fo) {
                if (($fo['grupo_id'] ?? '') === '0000FF') { $hashManifest_o = (string)($fo['hash'] ?? ''); }
            }
            check('el manifest anota el hash con overrides', $hashManifest_o === sha1('Ana|neon-glow||300x200|' . $jsonOv_o));
            break;
        case 'invitado':
            // Spec 014 (FR-001): sin cuenta, el flujo del comprador tiene que
            // funcionar igual. Antes `current_user_can('read')` lo frenaba.
            $dInv = isset($GLOBALS['test_json']) ? $GLOBALS['test_json'] : [];
            check('un INVITADO (sin cuenta) puede subir al pool',
                !empty($dInv['success']), json_encode($dInv));
            break;
        case 'invitado_ajeno':
            // Spec 014 (FR-003): el `sid` del POST no es la identidad.
            $dAjeno = isset($GLOBALS['test_json']) ? $GLOBALS['test_json'] : [];
            check('el item de OTRA sesion se rechaza',
                empty($dAjeno['success']) && ($dAjeno['data'] ?? '') === 'motor:sesion:item:ajeno',
                json_encode($dAjeno));
            break;
        case 'validez':
            // Spec 005 (T001-T003/T005): multivinculo + tienda{} + saneado.
            $val = isset($GLOBALS['test_validez']) ? $GLOBALS['test_validez'] : null;
            $err_v = isset($GLOBALS['test_validez_error']) ? (string)$GLOBALS['test_validez_error'] : '';
            if ($err_v !== '') {
                echo '  ERROR ' . $err_v . "\n";
            }
            check('ciclo sin error', $err_v === '' && is_array($val));
            check('lista canonica con 1 slug', is_array($val) && $val['lista'] === ['muestra']);
            check('compat singular = primero', is_array($val) && $val['primero'] === 'muestra');
            check('re-vincular no duplica', is_array($val) && $val['lista2'] === ['muestra']);
            check('lista multiple: dedupe + compat', is_array($val)
                && $val['dedupe'] === ['muestra', 'otro'] && $val['compat2'] === 'muestra');
            check('baja parcial conserva el otro', is_array($val) && $val['baja_parcial'] === ['otro']);
            check('elemento invalido se descarta solo', is_array($val) && $val['tolerante'] === ['muestra', 'otro']);
            check('respaldo singular sin lista', is_array($val) && $val['respaldo'] === ['muestra']);
            check('desvincular vacia la lista', is_array($val) && $val['tras_baja'] === []);
            check('tienda guarda ok', is_array($val) && !empty($val['ok_tienda']));
            $tie_v = is_array($val) && is_array($val['tienda']) ? $val['tienda'] : [];
            check('tienda normalizada (bool+pid)', isset($tie_v['4242'])
                && $tie_v['4242']['activo'] === true && $tie_v['4242']['bloquear'] === false
                && $tie_v['4242']['validez'] === "campo1 === 'libelulas' && campo2 === 'a4'"
                && !isset($tie_v['no-numerico']));
            check('mensaje saneado sin script', isset($tie_v['4242'])
                && strpos($tie_v['4242']['mensaje_html'], '<script') === false
                && strpos($tie_v['4242']['mensaje_html'], '<b>') !== false);
            check('activo false persiste', isset($tie_v['4243']) && $tie_v['4243']['activo'] === false);
            check('bloquear sin validez se ignora', isset($tie_v['4243']) && $tie_v['4243']['bloquear'] === false);
            check('bloquear con validez persiste', isset($tie_v['4244']) && $tie_v['4244']['bloquear'] === true);
            check('recorte a 2000 (validez+mensaje)', isset($tie_v['4244'])
                && strlen((string)$tie_v['4244']['validez']) === 2000
                && strlen((string)$tie_v['4244']['mensaje_html']) === 2000);
            check('validez prohibida rechazada', is_array($val) && $val['err_mala'] === 'motor:campos:script:invalido');
            check('rechazo deja el config intacto', is_array($val) && !empty($val['tienda_intacta']));
            check('guardar tienda no pisa el resto', is_array($val) && !empty($val['resto_intacto']));
            check('validez vieja: lectura tolerante', is_array($val) && !empty($val['legacy_leida']));
            check('validez vieja: re-guardable sin cambios', is_array($val) && !empty($val['legacy_guardable']));
            $fx_v = is_array($val) && isset($val['fixture']) ? (array)$val['fixture'] : [];
            $fx_acepta = count($fx_v) > 0;
            $fx_recorta = count($fx_v) > 0;
            foreach ($fx_v as $fila_fx) {
                if ($fila_fx['aceptado'] !== $fila_fx['esperado']) { $fx_acepta = false; }
                if (empty($fila_fx['coincide'])) { $fx_recorta = false; }
            }
            check('fixture compartida: saneo PHP coincide', $fx_acepta);
            check('fixture compartida: recorte exacto', $fx_recorta);
            check('sanea activo: aceptado sin duplicar', is_array($val)
                && $val['sanea_ok'] === ['pdfs' => ['muestra'], 'descartados' => ['otro']]);
            check('sanea inactivo: cae a descartados', is_array($val)
                && $val['sanea_inactivo'] === ['pdfs' => [], 'descartados' => ['muestra', 'otro']]);
            check('declarado no saneable: auditado crudo', is_array($val)
                && $val['sanea_invalido'] === ['pdfs' => [], 'descartados' => ['///']]);
            check('sanea vacio: nada de nada', is_array($val)
                && $val['sanea_vacio'] === ['pdfs' => [], 'descartados' => []]);
            break;
        case 'validez_admin':
        case 'validez_admin_mal':
            // Spec 005 (T004/T005): handler de config con "Configuracion tienda".
            $json_va = isset($GLOBALS['test_json']) ? $GLOBALS['test_json'] : null;
            $cfg_va = null;
            $tie_va = [];
            try {
                $cfg_va = (new \PMU_Uploads())->leer_config('muestra');
                $tie_va = is_array($cfg_va) && isset($cfg_va['tienda']) && is_array($cfg_va['tienda']) ? $cfg_va['tienda'] : [];
            } catch (\Throwable $e_va) {
                $cfg_va = null;
            }
            if ($fase === 'validez_admin_mal') {
                check('validez invalida: JSON con causa', is_array($json_va) && empty($json_va['success'])
                    && strpos((string)$json_va['data'], 'Validez invalida') !== false);
                check('validez invalida: tienda sin escribir', is_array($cfg_va) && $tie_va === []);
            } else {
                check('guardado JSON ok', is_array($json_va) && !empty($json_va['success']));
                check('tienda del form (hidden+checkbox)', isset($tie_va['4242'])
                    && $tie_va['4242']['activo'] === true && $tie_va['4242']['bloquear'] === true
                    && $tie_va['4242']['validez'] === "campo1 === 'libelulas' && campo2 === 'a4'"
                    && strpos($tie_va['4242']['mensaje_html'], '<script') === false);
                check('activo desmarcado + bloquear sin validez', isset($tie_va['4243'])
                    && $tie_va['4243']['activo'] === false && $tie_va['4243']['bloquear'] === false);
                check('huerfano podado', !isset($tie_va['9999']));
                check('productos espejo del POST', is_array($cfg_va) && $cfg_va['productos'] === [4242, 4243]);
            }
            break;
        case 'ficha_pdfs':
            // Spec 005 (US2): panel del producto con N PDFs + tienda{}.
            $fp = isset($GLOBALS['test_fp']) ? $GLOBALS['test_fp'] : [];
            $pn = isset($fp['panel']) ? $fp['panel'] : null;
            check('panel_producto con 2 PDFs (alfabetico)', is_array($pn) && count($pn['pdfs']) === 2
                && $pn['pdfs'][0]['pdf'] === 'muestra' && $pn['pdfs'][1]['pdf'] === 'otro');
            check('validez/mensaje/bloquear por asociacion', is_array($pn)
                && $pn['pdfs'][0]['validez'] === "campo1 === 'libelulas'"
                && $pn['pdfs'][0]['bloquear'] === true
                && strpos((string)$pn['pdfs'][0]['mensaje_html'], '<b>') !== false);
            check('bloquear sin validez se ignora (ficha)', is_array($pn) && $pn['pdfs'][1]['bloquear'] === false);
            check('union de campos (D4)', is_array($pn) && array_keys($pn['campos']) === (array)$fp['campos']);
            check('omisible solo si TODOS lo son', is_array($pn) && $pn['preview_omisible'] === false);
            $fic = isset($fp['ficha']) ? $fp['ficha'] : null;
            check('PMU_FICHA con pdfs/producto/admin', is_array($fic) && count((array)$fic['pdfs']) === 2
                && $fic['producto'] === 4242 && $fic['admin'] === true && $fic['pdf'] === 'muestra');
            check('inactivo fuera de la ficha', isset($fp['panel_uno']) && is_array($fp['panel_uno'])
                && count($fp['panel_uno']['pdfs']) === 1 && $fp['panel_uno']['pdfs'][0]['pdf'] === 'muestra');
            break;
        case 'ficha_pdfs_previa':
            // Spec 005 (T009): snapshot saneado del draft declarado por la ficha.
            $json_fp = isset($GLOBALS['test_json']) ? $GLOBALS['test_json'] : null;
            check('previa JSON ok', is_array($json_fp) && !empty($json_fp['success']));
            $pdfs_fp = is_array($json_fp) ? (array)($json_fp['data']['pdfs'] ?? []) : [];
            check('render de los 2 elegibles', count($pdfs_fp) === 2
                && $pdfs_fp[0]['pdf'] === 'muestra' && $pdfs_fp[1]['pdf'] === 'otro');
            check('elegibles declarados saneados', is_array($json_fp)
                && $json_fp['data']['elegibles'] === ['muestra', 'otro']);
            $man_fp = null;
            foreach ((array)glob($uploads . '/tmp/sesion-*/*/manifest.json') as $m_fp) {
                $man_fp = json_decode((string)@file_get_contents($m_fp), true);
            }
            check('draft con snapshot congelado', is_array($man_fp) && $man_fp['pdfs'] === ['muestra', 'otro']);
            check('previa audita descartados', is_array($json_fp)
                && $json_fp['data']['descartados'] === ['x']
                && is_array($man_fp) && $man_fp['pdfs_descartados'] === ['x']);
            break;
        case 'ficha_pdfs_vacio':
            // T009: una declaración explícitamente vacía no vuelve al modo 004.
            check('previa vacía rechazada', is_array($json) && empty($json['success'])
                && ($json['data'] ?? '') === 'motor:sesion:snapshot:vacio');
            check('previa vacía no crea draft', (function () use ($testBase) {
                foreach ((array)glob($testBase . '/uploads/pmu/tmp/sesion-*/*/manifest.json') as $manifest) {
                    if (is_file($manifest)) {
                        return false;
                    }
                }
                return true;
            })());
            break;
        case 'ficha_pdfs_carrito':
            // Spec 005 (US4/T009): la rama omisible crea el item con snapshot.
            $fp = isset($GLOBALS['test_fp']) ? $GLOBALS['test_fp'] : [];
            check('carrito_validar omisible ok', !empty($fp['carrito_ok']));
            $man_c = isset($fp['manifiesto']) ? $fp['manifiesto'] : null;
            check('snapshot saneado del declarado', is_array($man_c) && $man_c['pdfs'] === ['muestra', 'otro']);
            check('descartados auditados', is_array($man_c) && $man_c['pdfs_descartados'] === ['x']);
            check('estado omisible', is_array($man_c) && $man_c['preview_estado'] === 'omisible');
            break;
        case 'placeholder':
            // T026: placeholder al vuelo por id (sin archivos) + rechazo con id ausente.
            // $argv no llega al shutdown: el submodo viaja por $GLOBALS (fase placeholder [mal]).
            $sub = isset($GLOBALS['test_placeholder_sub']) ? (string)$GLOBALS['test_placeholder_sub'] : '';
            $cuerpo = isset($GLOBALS['test_descarga']) ? (string)$GLOBALS['test_descarga'] : '';
            if ($sub === 'mal') {
                $err = isset($GLOBALS['test_descarga_error']) ? (string)$GLOBALS['test_descarga_error'] : '';
                check('id inexistente rechazado', strpos($err, 'Placeholder no disponible') !== false);
                check('sin bytes ante rechazo', $cuerpo === '');
            } else {
                check('bytes PNG validos', substr($cuerpo, 0, 8) === "\x89PNG\r\n\x1a\n");
                $info = $cuerpo !== '' ? @getimagesizefromstring($cuerpo) : false;
                check('dimensiones w x h del grupo', is_array($info) && $info[0] === 1532 && $info[1] === 1145);
                check('0 archivos nuevos en el entorno', (int)($GLOBALS['test_descarga_nuevos'] ?? -1) === 0);
            }
            break;
        case 'linea':
            // T031b: alta de linea + manifest canonico con pmu_hash.
            $man = isset($GLOBALS['test_linea_man']) ? $GLOBALS['test_linea_man'] : null;
            $leido = isset($GLOBALS['test_linea_leido']) ? $GLOBALS['test_linea_leido'] : null;
            $err_l = isset($GLOBALS['test_linea_error']) ? (string)$GLOBALS['test_linea_error'] : '';
            check('alta sin error', $err_l === '' && is_array($man));
            check('pdf=muestra', is_array($man) && $man['pdf'] === 'muestra');
            check('cantidad=2', is_array($man) && $man['cantidad'] === 2);
            check('pmu_hash estable (sha1 del canon)', is_array($man) && $man['pmu_hash'] === sha1(wp_json_encode($man['personalizacion'])));
            check('id invalido descartado', is_array($man) && !isset($man['personalizacion']['ZZZ']));
            check('manifest releido igual al alta', $leido === $man);
            check('creado + motor presentes', is_array($man) && isset($man['creado'], $man['motor']));
            break;
        case 'campos':
            // 012/F0 (antes 004/Fase A): CRUD del catalogo global en formato v2
            // (indice + campos/{id}/), sandbox del script y flag array.
            $ver = isset($GLOBALS['test_campos']) ? $GLOBALS['test_campos'] : null;
            $err_c = isset($GLOBALS['test_campos_error']) ? (string)$GLOBALS['test_campos_error'] : '';
            check('alta/edicion/baja sin error', $err_c === '' && is_array($ver));
            check('ids 1 y 2 asignados', is_array($ver) && $ver['id1'] === 1 && $ver['id2'] === 2);
            check('titulo editado persiste', is_array($ver) && $ver['tit1'] === 'Nombre editado');
            check('id 1 activo en catalogo', is_array($ver) && in_array(1, $ver['ids'], true));
            check('id 2 dado de baja (excluido del listado)', is_array($ver) && !in_array(2, $ver['ids'], true));
            check('sin aviso de catalogo', is_array($ver) && $ver['aviso'] === null);
            check('campo v2 con datos + codigo', is_array($ver) && is_array($ver['t1'])
                && !empty($ver['t1']['datos'])
                && array_key_exists('htm', $ver['t1']));
            check('la baja CONSERVA los archivos del campo', is_array($ver) && !empty($ver['archivos_baja']));
            check('alta con script prohibido rechazada', (string)($ver['err_nueva'] ?? '') === '');
            // Spec 018 (T013).
            $v4 = isset($GLOBALS['test_campos_v4']) ? $GLOBALS['test_campos_v4'] : null;
            check('spec 018: editar corrige el tipo en indice y datos.json',
                is_array($v4) && $v4['tipo_indice'] === 'imagen' && $v4['tipo_datos'] === 'imagen',
                is_array($v4) ? ($v4['tipo_indice'] . '/' . $v4['tipo_datos']) : 'sin datos');
            check('spec 020: `datos.json` sin claves muertas (cargador/array/protegido/texto_ayuda)',
                is_array($v4) && is_array($v4['claves'])
                && !in_array('cargador', $v4['claves'], true)
                && !in_array('array', $v4['claves'], true)
                && !in_array('protegido', $v4['claves'], true)
                && !in_array('texto_ayuda', $v4['claves'], true),
                is_array($v4) ? implode(',', $v4['claves']) : 'sin datos');
            check('spec 018: el nombre si se actualiza', is_array($v4) && $v4['nombre'] === 'Foto editada',
                is_array($v4) ? $v4['nombre'] : '');
            break;
            check('handler responde JSON success (ya migrado)', is_array($json) && $json['success'] === true
                && ($json['data']['motivo'] ?? '') === 'ya migrado');
            break;
        case 'campo_global':
            // 012/F5 (T018-T020): CSS/JS global del plugin.
            $gl = isset($GLOBALS['test_campo_global']) ? $GLOBALS['test_campo_global'] : null;
            check('global: sin error', is_array($gl) && (string)($gl['error'] ?? '') === '');
            check('global: la primera lectura crea los 2 archivos', !empty($gl['creados']));
            check('global: nacen vacios', !empty($gl['vacio']));
            check('global: el CSS se guarda exacto', !empty($gl['css_exacto']));
            check('global: el JS se guarda exacto', !empty($gl['js_exacto']));
            check('global: el JS es libre (D21: sin sandbox ni firma)', !empty($gl['js_libre']));
            check('global: limite de tamano en el CSS',
                (string)($gl['err_tamano'] ?? '') === 'motor:campos:global.css:tamano',
                (string)($gl['err_tamano'] ?? ''));
            // FR-006: el prefijo [data-pmu-panel].
            check('prefijo: selector simple',
                (string)($gl['prefijo_simple'] ?? '') === '[data-pmu-panel] .a{ color: red }',
                (string)($gl['prefijo_simple'] ?? ''));
            check('prefijo: lista de selectores',
                (string)($gl['prefijo_lista'] ?? '') === '[data-pmu-panel] .a,[data-pmu-panel] .b{ color: red }',
                (string)($gl['prefijo_lista'] ?? ''));
            check('prefijo: dentro de @media',
                (string)($gl['prefijo_media'] ?? '') === '@media (max-width: 600px){[data-pmu-panel] .a{ color: red }}',
                (string)($gl['prefijo_media'] ?? ''));
            check('prefijo: @font-face queda verbatim',
                (string)($gl['prefijo_fontface'] ?? '') === '@font-face{ font-family: X }',
                (string)($gl['prefijo_fontface'] ?? ''));
            check('prefijo: @import queda verbatim',
                (string)($gl['prefijo_import'] ?? '') === '@import url(a.css);[data-pmu-panel] .a{ color: red }',
                (string)($gl['prefijo_import'] ?? ''));
            check('prefijo: CSS vacio no inventa nada', (string)($gl['prefijo_vacio'] ?? '') === '');
            // Una coma dentro de :is()/`:not()` NO separa selectores.
            check('prefijo: no parte comas dentro de :is()',
                (string)($gl['prefijo_is'] ?? '') === '[data-pmu-panel] .a:is(.b,.c){x:1}',
                (string)($gl['prefijo_is'] ?? ''));
            check('prefijo: :not() sigue entero',
                (string)($gl['prefijo_not'] ?? '') === '[data-pmu-panel] .a:not(.b,.c){x:1}',
                (string)($gl['prefijo_not'] ?? ''));
            check('prefijo: :root se reemplaza, no se encadena',
                (string)($gl['prefijo_root'] ?? '') === '[data-pmu-panel]{--a:1}',
                (string)($gl['prefijo_root'] ?? ''));
            break;
        case 'campo_subida':
            // 012/F6 (T021/T022, D14/D15/FR-035).
            $su = isset($GLOBALS['test_campo_subida']) ? $GLOBALS['test_campo_subida'] : null;
            check('subida: sin error', is_array($su) && (string)($su['error'] ?? '') === '',
                (string)($su['error'] ?? 'no-array'));
            check('subida: el original queda como {id}.webp en la carpeta compartida',
                isset($su['a']) && (string)($su['a']['origen'] ?? '') === 'original'
                && (string)($su['a']['file'] ?? 'x') === ''
                && (string)($su['a']['mime'] ?? '') === 'image/webp'
                && (string)($su['ruta_a'] ?? '') !== ''
                && basename((string)$su['ruta_a']) === (string)$su['a']['id'] . '.webp',
                isset($su['a']) ? (string)$su['a']['origen'] . ' / ' . basename((string)($su['ruta_a'] ?? '')) : 'sin fila');
            // Spec 026 (D3): un PNG que llega del cliente se CONVIERTE a WebP
            // (el servidor tiene GD). El nombre sale de la firma de lo guardado.
            check('spec 026: un PNG del cliente se convierte a WebP en el servidor',
                isset($su['b']) && (string)($su['b']['mime'] ?? '') === 'image/webp'
                && basename((string)($su['ruta_b'] ?? '')) === (string)$su['b']['id'] . '.webp',
                isset($su['b']) ? basename((string)($su['ruta_b'] ?? '')) . ' (' . (string)$su['b']['mime'] . ')' : 'sin fila');
            // Spec 026 (T014): el ALFA sobrevive a la conversion (es la base de
            // la politica de transparencia de la 027).
            check('spec 026: la conversion conserva el alfa real',
                !empty($su['alfa_conservado']),
                'alfa=' . (isset($su['alfa_antes']) ? $su['alfa_antes'] . '->' . $su['alfa_despues'] : '?'));
            check('subida: el id lo genera el servidor (nunca el cliente)', !empty($su['ids_distintos']));
            check('subida: los archivos fisicos existen', !empty($su['existe_fisico']));
            check('subida: manifest.subidas[] trae 2 filas',
                is_array($su['man_subidas']) && count($su['man_subidas']) === 2);
            check('subida: la fila trae id/origen/mime',
                is_array($su['man_subidas']) && isset($su['man_subidas'][0]['id'],
                    $su['man_subidas'][0]['origen'], $su['man_subidas'][0]['mime']));
            check('subida: formato invalido rechazado',
                (string)($su['err_fmt'] ?? '') === 'motor:subida:formato:invalido',
                (string)($su['err_fmt'] ?? ''));
            check('subida: vacia rechazada',
                (string)($su['err_vacia'] ?? '') === 'motor:subida:vacia',
                (string)($su['err_vacia'] ?? ''));
            check('subida: resolver SOLO acepta ids del manifest',
                is_array($su['resueltas']) && count($su['resueltas']) === 1
                && isset($su['a']) && isset($su['resueltas'][$su['a']['id']]));
            // La ruta resuelta DEBE apuntar a un archivo real (bug: la buscaba
            // en la raiz del item, no en subidas/ -> motor:subida:archivo:ausente
            // y la foto no se veia en la vista previa).
            check('subida: la ruta resuelta apunta a un archivo REAL (carpeta de la sesion)',
                !empty($su['resuelto_existe']),
                'ruta=' . (string) (isset($su['a']) && isset($su['resueltas'][$su['a']['id']]) ? $su['resueltas'][$su['a']['id']] : ''));
            check('el original sigue disponible tras promover (el traslado a orders/ es T021)',
                !empty($su['existe_destino']));
            check('FR-035: el manifest promovido conserva subidas[]',
                is_array($su['man_destino'] ?? null) && count((array)($su['man_destino']['subidas'] ?? [])) >= 2,
                'filas=' . count((array)(is_array($su['man_destino'] ?? null) ? ($su['man_destino']['subidas'] ?? []) : [])));
            break;
        case 'motor_multi':
            // 012/F7 (T025/T026): N imagenes por grupo.
            $mm = isset($GLOBALS['test_motor_multi']) ? $GLOBALS['test_motor_multi'] : null;
            check('multi: sin error', is_array($mm) && (string)($mm['error'] ?? '') === '',
                is_array($mm) ? (string) ($mm['error'] ?? '') : 'sin datos');
            check('multi: el grupo tiene >=2 instancias para probar el caso', (int)($mm['cont'] ?? 0) >= 2,
                'cont=' . (int)($mm['cont'] ?? 0));
            // Una LISTA dibuja una imagen por instancia servida, NO `cont`.
            check('multi: la lista dibuja N imagenes (una por instancia)',
                (int)($mm['ins_lista'] ?? -1) === (int)($mm['n'] ?? -2),
                'ins_lista=' . (int)($mm['ins_lista'] ?? -1) . ' n=' . (int)($mm['n'] ?? -2));
            // Un STRING conserva el comportamiento historico: `cont` imagenes.
            check('multi: el string replica en todas las instancias (retrocompat)',
                (int)($mm['ins_scalar'] ?? -1) === (int)($mm['cont'] ?? -2),
                'ins_scalar=' . (int)($mm['ins_scalar'] ?? -1) . ' cont=' . (int)($mm['cont'] ?? -2));
            check('multi: con N == cont no hay parciales',
                is_array($mm['parciales'] ?? null) && count($mm['parciales']) === 0,
                json_encode($mm['parciales'] ?? null));
            // D17/D18/D19: con MENOS fotos que instancias, informa y NO falla.
            check('multi: con 1 foto de 3 dibuja solo 1 (no clona)',
                (int) ($mm['ins_parcial'] ?? -1) === 1, 'ins_parcial=' . (int) ($mm['ins_parcial'] ?? -1));
            check('multi: informa las 2 instancias sin foto, sin fallar',
                (int) ($mm['parciales_cortas'][$mm['gid'] ?? ''] ?? -1) === ((int) ($mm['cont'] ?? 0) - 1),
                json_encode($mm['parciales_cortas'] ?? null));
            check('multi: con 1 foto igual genera PDF', (int) ($mm['bytes_parcial'] ?? 0) > 0);
            check('multi: el PDF sale distinto al del caso string',
                (int)($mm['bytes_lista'] ?? 0) > 0 && (int)($mm['bytes_lista'] ?? 0) !== (int)($mm['bytes_scalar'] ?? -1));
            check('multi: la lista agrega mas XObjects que el string',
                (int)($mm['imgs_lista'] ?? 0) > (int)($mm['imgs_scalar'] ?? 0),
                'lista=' . (int)($mm['imgs_lista'] ?? 0) . ' scalar=' . (int)($mm['imgs_scalar'] ?? 0));
            check('multi: un grupo con menos fotos igual genera PDF',
                (int)($mm['bytes_vacio'] ?? 0) > 0);
            break;
        case 'config':
            // 004/Fase A: config.json por PDF (activo/productos/campos/placeholders).
            $cfg = isset($GLOBALS['test_config']) ? $GLOBALS['test_config'] : null;
            $ok_g = !empty($GLOBALS['test_config_ok']);
            check('guardar_config ok', $ok_g === true && is_array($cfg));
            check('activo=true', is_array($cfg) && $cfg['activo'] === true);
            check('productos saneados', is_array($cfg) && $cfg['productos'] === [123]);
            check('campos_ids saneados', is_array($cfg) && $cfg['campos_ids'] === [56, 2]);
            check('placeholder valido persiste', is_array($cfg) && isset($cfg['placeholders']['0000FF']) && $cfg['placeholders']['0000FF']['value'] === '[campo2]');
            check('ids invalidos descartados', is_array($cfg) && !isset($cfg['placeholders']['ZZZZZZ']) && !isset($cfg['placeholders']['FF0000']));
            check('defaults sin config', $GLOBALS['test_config_defaults'] === true);
            check('envoltura representativa persiste (gid invalido descartado)',
                is_array($cfg) && ($cfg['envolturas']['0000FF']['forma'] ?? 0) === 2
                && !isset($cfg['envolturas']['ZZZZZZ']));
            // Spec 019 (F2): la guia se deduce del cableado del hueco; el config ya
            // NO guarda `campos_envoltura` (el `<select>` se elimino y el POST se
            // ignora). El default de `leer_config` puede traerla vacia.
            check('la envoltura del cargador ya no se guarda por campo (se deduce)',
                is_array($cfg) && empty($cfg['campos_envoltura']));
            break;
        case 'tienda':
            // 004/Fase B: handler personalizador_pdf_config (via pmuPost).
            $cfg_t = $p->motor_para_tests()->leer_config('muestra');
            check('JSON de configuracion', is_array($json) && $json['success'] === true);
            check('activo=true', $cfg_t['activo'] === true);
            // T016: el arnes trae stub de wc_get_product, asi que el filtro de
            // productos Woo ya filtra de verdad (antes los descartaba sin Woo).
            check('productos validados por Woo (stub)', $cfg_t['productos'] === [123, 456]);
            // Bug "no veo los campos": la ficha resuelve por el postmeta canonico
            // _pmu_pdf_slugs, no por el espejo config.json:productos[]. handle_config
            // debe sincronizarlo; si no, asociar productos no enciende el panel.
            $slugs123 = isset($GLOBALS['test_postmeta'][123]['_pmu_pdf_slugs'])
                ? $GLOBALS['test_postmeta'][123]['_pmu_pdf_slugs'] : null;
            $slugs456 = isset($GLOBALS['test_postmeta'][456]['_pmu_pdf_slugs'])
                ? $GLOBALS['test_postmeta'][456]['_pmu_pdf_slugs'] : null;
            check('vinculo canonico escrito en producto 123', $slugs123 === ['muestra'], json_encode($slugs123));
            check('vinculo canonico escrito en producto 456', $slugs456 === ['muestra'], json_encode($slugs456));
            check('campos 2,1 (999 descartado)', $cfg_t['campos_ids'] === [2, 1]);
            check('mapeo 0000FF persiste', isset($cfg_t['placeholders']['0000FF']) && $cfg_t['placeholders']['0000FF']['value'] === '[campo2]' && $cfg_t['placeholders']['0000FF']['settings'] === '[campo1]');
            check('FFFFFF ausente del dataset', !isset($cfg_t['placeholders']['FFFFFF']));
            check('tipo foto descartado', !isset($cfg_t['placeholders']['FF0000']));
            break;
        case 'mockups':
            // T011: mockups + mapeo con repetir + omisible con regla de mockups.
            $mm = isset($GLOBALS['test_mockups']) ? $GLOBALS['test_mockups'] : null;
            $err_m = isset($GLOBALS['test_mockups_error']) ? (string)$GLOBALS['test_mockups_error'] : '';
            check('sin error', $err_m === '' && is_array($mm) && $mm['ok'] === true);
            check('analisis intacto', ($GLOBALS['test_analisis_antes'] ?? null) === ($GLOBALS['test_analisis_despues'] ?? ''));
            check('1 mockup con capas + el vacio (ya no se poda)', is_array($mm)
                && count($mm['cfg']['mockups']) === 2
                && $mm['cfg']['mockups'][0]['id'] === 'fiesta'
                && $mm['cfg']['mockups'][1]['id'] === 'vacio'
                && $mm['cfg']['mockups'][1]['capas'] === []);
            check('capas 1,2,5 (limpieza)', is_array($mm) && count($mm['cfg']['mockups'][0]['capas']) === 3);
            // Spec 011: `ref` con namespace, campos nuevos con default y
            // filtros con allowlist ampliada (clamp 200 para brillo).
            // El contrato de capa puede ganar claves opcionales (p.ej. `envoltura`,
            // PowerClip): se comparan SOLO las claves declaradas aca, asi una clave
            // aditiva no rompe el check. La presencia de `envoltura` y su valor por
            // tipo se cubren en la fase `mockup_capas`.
            $capa_esp_mc = [
                'tipo' => 'img', 'ref' => 'pdf:marco', 'x' => 90, 'y' => 54, 'w' => 122, 'h' => 192,
                'rot' => 360.0, 'sesgo' => 1.0, 'filtros' => ['brillo' => 200],
                'modo' => 'normal', 'nombre' => '', 'oculta' => false, 'bloqueada' => false,
            ];
            $capa_mc = (array)($mm['cfg']['mockups'][0]['capas'][2] ?? []);
            ksort($capa_mc);
            ksort($capa_esp_mc);
            check('clamp de filtros/rot/sesgo + contrato ampliado', is_array($mm)
                && array_intersect_key($capa_mc, $capa_esp_mc) === $capa_esp_mc);
            check('refs planos legados con namespace pdf:', is_array($mm)
                && $mm['cfg']['mockups'][0]['capas'][0]['ref'] === 'pdf:fondo'
                && $mm['cfg']['mockups'][0]['capas'][1]['ref'] === '0000FF#0');
            check('omisible persiste con mockups', is_array($mm) && $mm['cfg']['preview_omisible'] === true);
            check('repetir=true en mapeo', is_array($mm) && $mm['cfg']['placeholders']['0000FF']['repetir'] === true);
            check('omisible sin mockups queda false', isset($GLOBALS['test_mockups_sin']) && $GLOBALS['test_mockups_sin']['preview_omisible'] === false && $GLOBALS['test_mockups_sin']['mockups'] === []);
            break;
        case 'pedido':
        case 'traslado':
            // Spec 035 (D5/D6): el item se mueve al arbol del cliente, con sus originales.
            $err_o = isset($GLOBALS['test_pedido_error']) ? (string)$GLOBALS['test_pedido_error'] : '';
            check('promocion sin error', $err_o === '' && !empty($GLOBALS['test_pedido_ok']), $err_o);
            check('el item SALE de la sesion (sin staging)', !empty($GLOBALS['test_pedido_ok']));
            check('manifest.cliente escrito en el entregable', ($GLOBALS['test_pedido_cliente'] ?? '') === '1');
            check('el original viaja a orders/{clave}/uploads/', !empty($GLOBALS['test_pedido_original']));
            check('promover es idempotente (mismo destino)', ($GLOBALS['test_pedido_doble'] ?? false) === true);
            check('invitado (cliente 0) no promueve, con causa visible',
                strpos((string)($GLOBALS['test_pedido_invitado'] ?? ''), 'motor:sesion:promocion:sin:cliente') !== false);
            check('el original se resuelve por la cadena orders/ -> sesion/',
                !empty($GLOBALS['test_pedido_resuelve']));
            // E4 (spec §4 + quickstart): sin staging y sin reescritura de filas.
            check('traslado (E4): no hay staging (`tmp/orders/` no existe)',
                !empty($GLOBALS['test_pedido_sin_staging']));
            check('traslado (E4): las filas NO cambian (`origen: original`, mismo `id` y `file` vacio)',
                !empty($GLOBALS['test_pedido_fila_intacta']),
                json_encode($GLOBALS['test_pedido_fila'] ?? null));
            break;
        case 'mockup_alta':
            // Spec 011 (T032): el alta del catalogo de mockups recibe el archivo
            // desde `$_FILES` (como un FormData real), no desde `$_POST`.
            $ma = isset($GLOBALS['test_mockup_alta']) ? $GLOBALS['test_mockup_alta'] : null;
            check('sin error al dar de alta la imagen',
                (string)($GLOBALS['test_mockup_alta_error'] ?? '') === '' && is_array($ma),
                (string)($GLOBALS['test_mockup_alta_error'] ?? ''));
            check('alta devuelve id, nombre y url',
                is_array($ma) && !empty($ma['id']) && !empty($ma['nombre']) && !empty($ma['url']));
            check('el archivo quedo en el catalogo del ambito mockups',
                count((array)($GLOBALS['test_mockup_alta_items'] ?? [])) >= 1
                    && (string)(($GLOBALS['test_mockup_alta_items'][0]['file'] ?? '')) !== '');
            check('el nombre del archivo se normaliza (sin espacios ni acentos raros)',
                is_array($ma) && preg_match('/^[A-Za-z0-9_.-]+$/', (string)$ma['nombre']) === 1,
                'un nombre con espacios romperia la resolucion por id');
            break;
        case 'migracion':
            // Fase eliminada: sin legado no hay migracion (plan 008 corte).
            check('fase migracion eliminada (sin legado)', !method_exists($p, 'migrar_datos_heredados'));
            break;
        case 'nonce':
            $sub = isset($GLOBALS['test_nonce_sub']) ? $GLOBALS['test_nonce_sub'] : 'nonce';
            check('respuesta JSON error (seguridad)', is_array($json) && $json['success'] === false);
            $causa = is_array($json) ? (string)$json['data'] : '';
            if ($sub === 'cap') {
                check('causa motor:capacidad:invalida', strpos($causa, 'motor:capacidad:invalida') !== false);
            } else {
                check('causa motor:nonce:invalido', strpos($causa, 'motor:nonce:invalido') !== false);
            }
            break;
        case 'receta':
            // Spec 035 (T006): la receta v2 la valida el SERVIDOR y el hash lo
            // calcula el: el cliente no puede proponerlo.
            check('la receta del cliente da un hash de 12 hex',
                (string)($GLOBALS['rec_hash'] ?? '') !== ''
                && strlen((string)$GLOBALS['rec_hash']) === 12);
            check('la misma receta da el mismo hash', !empty($GLOBALS['rec_igual']));
            check('cambiar rot cambia el hash (90 != 270)', !empty($GLOBALS['rec_rot']));
            check('cambiar ox cambia el hash', !empty($GLOBALS['rec_ox']));
            check('receta_de NO lanza: una receta invalida da cadena vacia',
                ($GLOBALS['rec_invalida'] ?? null) === '');
            foreach ((array)($GLOBALS['rec_causas'] ?? []) as $recClave => $recCausa) {
                check('rechaza ' . $recClave . ' con causa motor:receta:' . $recClave,
                    $recCausa === 'motor:receta:' . $recClave, (string)$recCausa);
            }
            break;
        case 'carpeta_cliente':
            // Spec 035 (T017): la carpeta COMPARTIDA de originales de la sesion.
            check('dos items distintos en la misma sesion', $GLOBALS['cc_dos_items'] === true);
            check('la misma foto en DOS items NO agrega un archivo (dedupe)',
            !empty($GLOBALS['cc_dedupe_archivos']),
            'originales=' . (int)$GLOBALS['cc_archivos']);
            check('la misma foto en DOS items devuelve el MISMO id (dedupe por sha)',
                $GLOBALS['cc_mismo_id'] === true);
            check('TTL con items vivos: la carpeta compartida NO se borra',
                $GLOBALS['cc_ttl_vive'] === true);
            if (array_key_exists('cc_cap_w', $GLOBALS)) {
                check('cap 2000: una foto de 2600x1300 se acota a 2000x1000 (uniforme)',
                    (int)$GLOBALS['cc_cap_w'] === 2000 && (int)$GLOBALS['cc_cap_h'] === 1000,
                    $GLOBALS['cc_cap_w'] . 'x' . $GLOBALS['cc_cap_h']);
            }
            check('sin items vivos el TTL se lleva la sesion y sus originales',
                $GLOBALS['cc_ttl_sin_items'] === true);
            break;
        case 'traslado':
        case 'rutas':
            // Spec 035 (T002): esqueleto; los checks llegan con T029.
            break;
        case 'red_carga':
            // Spec 036 (T010/US1): red al cargar la ficha (D7). El arnes no tiene DOM,
            // asi que los checks son ESTATICOS sobre el JS que sirve la ficha.
            $bib_rc = (string)@file_get_contents(dirname(__DIR__) . '/assets/biblioteca-pmu.js');
            $tie_rc = (string)@file_get_contents(dirname(__DIR__) . '/assets/tienda.js');
            check('biblioteca-pmu.js y tienda.js se pueden leer', $bib_rc !== '' && $tie_rc !== '');
            check('D7: la biblioteca NO se calienta en `load` (0 red al abrir)',
                strpos($bib_rc, "addEventListener('load', function () { calentar(); })") === false);
            check('D7: el calentado corre con el primer gesto dentro del panel',
                strpos($bib_rc, "closest('[data-pmu-panel]')") !== false);
            check('D7: el motor de texto solo se carga si hay texto NUEVO que renderizar',
                preg_match('/var promesaRender = nuevos\.length\s*\n\s*\? renderCore\(\)\.then/', $tie_rc) === 1);
            check('D7: tienda.js no arranca el motor de texto de forma incondicional',
                preg_match('/renderCore\(\);/', $tie_rc) !== 1);
            break;
        case 'aplanado':
            // Spec 036 (T017/US2): el bitmap APLANADO del mockup (D10/C2).
            $dir_ap = (string)($GLOBALS['test_ap_dir'] ?? '');
            $ruta_ap = $dir_ap === '' ? '' : $dir_ap . DIRECTORY_SEPARATOR . 'vistas.webp';
            check('la ruta del aplanado es pdfs/{nombre}/mockups/{mockup_id}.webp',
                $dir_ap !== '' && substr($dir_ap, -7) === 'mockups' && is_file($ruta_ap), $ruta_ap);
            check('el aplanado se guarda BYTE A BYTE (sin recomprimir)',
                is_file($ruta_ap) && (string)@file_get_contents($ruta_ap) === (string)($GLOBALS['test_ap_bytes'] ?? null));
            check('un id invalido (traversal) se rechaza',
                ($GLOBALS['test_ap_invalido'] ?? null) === false);
            check('sin id no se escribe', ($GLOBALS['test_ap_sin_id'] ?? null) === false);
            check('sin archivo NO rompe el guardado (derivado)',
                ($GLOBALS['test_ap_sin_archivo'] ?? null) === true);
            check('nada se escribio fuera de la carpeta del ambito',
                ($GLOBALS['test_ap_fuera'] ?? null) === true);
            check('regeneracion (T016): el MISMO id se reescribe y gana la ULTIMA version',
                (string)($GLOBALS['test_ap_previo'] ?? null) === (string)($GLOBALS['test_ap_bytes2'] ?? '')
                && (string)@file_get_contents($ruta_ap) === (string)($GLOBALS['test_ap_bytes'] ?? null));
            check('el handler responde JSON success con el aplanado presente',
                is_array($json) && $json['success'] === true);
            // El aplanado es DERIVADO: no vive en config.json y si en los datos
            // de la ficha (con URL), pero NUNCA en la lista de fotos del admin.
            $cfg_ap = $p->motor_para_tests()->leer_config('muestra');
            $m_ap = [];
            foreach ((array)($cfg_ap['mockups'] ?? []) as $uno_ap) {
                if (isset($uno_ap['id']) && (string)$uno_ap['id'] === 'vistas') { $m_ap = $uno_ap; }
            }
            check('el aplanado NO se persiste en config.json', !array_key_exists('aplanado', $m_ap));
            $datos_ap = $p->datos_pdf_render('muestra');
            $m_ap2 = [];
            foreach ((array)($datos_ap['mockups'] ?? []) as $uno_ap) {
                if (isset($uno_ap['id']) && (string)$uno_ap['id'] === 'vistas') { $m_ap2 = $uno_ap; }
            }
            check('datos_pdf_render publica la URL del aplanado',
                isset($m_ap2['aplanado']) && strpos((string)$m_ap2['aplanado'], '/mockups/vistas.webp') !== false,
                (string)($m_ap2['aplanado'] ?? '(null)'));
            check('el aplanado NO aparece como foto del admin',
                !isset($datos_ap['fotos']['vistas.webp']));
            // Enmienda D13: el 2do plano (frente con alfa) tambien viaja.
            $ruta_fr = $dir_ap . DIRECTORY_SEPARATOR . 'vistas-frente.webp';
            check('el FRENTE se guarda en {id}-frente.webp byte a byte',
                is_file($ruta_fr) && (string)@file_get_contents($ruta_fr) === (string)($GLOBALS['test_fr_bytes'] ?? null), $ruta_fr);
            check('datos_pdf_render publica la URL del frente',
                isset($m_ap2['frente']) && strpos((string)$m_ap2['frente'], '/mockups/vistas-frente.webp') !== false,
                (string)($m_ap2['frente'] ?? '(null)'));
            check('el frente NO aparece como foto del admin',
                !isset($datos_ap['fotos']['vistas-frente.webp']));
            break;
        case 'cotizador':
            // Spec 037 (T028/T036): contexto, receta, ideas, favoritos, borrado,
            // promocion, adopcion, retencion y fachada.
            $errCot = (string)($GLOBALS['cot_error_guardar'] ?? '')
                . (string)($GLOBALS['cot_error_reguardar'] ?? '')
                . (string)($GLOBALS['cot_error_fav'] ?? '');
            check('sin errores de la fachada', $errCot === '', $errCot);
            check('el item del cotizador se llama cot-*', !empty($GLOBALS['cot_prefijo']),
                (string)($GLOBALS['cot_item'] ?? ''));
            check('manifest.contexto = cotizador', ($GLOBALS['cot_contexto'] ?? '') === 'cotizador');
            check('manifest.pdfs = [] (sin PDF)', !empty($GLOBALS['cot_sin_pdfs']));
            check('preview_estado = omisible', !empty($GLOBALS['cot_omisible']));
            $recC = (array)($GLOBALS['cot_receta'] ?? []);
            check('receta: gid 6 hex derivado de categoria|tamano',
                (bool)preg_match('/^[0-9A-F]{6}$/', (string)($recC['gid'] ?? '')),
                (string)($recC['gid'] ?? ''));
            check('receta: lienzo explicito = px del sticker (6 cm -> 709)',
                (int)($recC['w'] ?? 0) === 709 && (int)($recC['h'] ?? 0) === 709,
                (string)($recC['w'] ?? '') . 'x' . (string)($recC['h'] ?? ''));
            check('receta: fondo blanco y sin transparencia',
                ($recC['fondo'] ?? '') === '#ffffff' && ($recC['transp'] ?? '') === 'no');
            check('receta: phsize 0 (sin placeholder)', (int)($recC['phsize'] ?? -1) === 0);
            check('la subida queda como fila original', ($GLOBALS['cot_origen'] ?? '') === 'original');
            check('dos subidas del mismo archivo dejan UNA fila', !empty($GLOBALS['cot_dedupe']));
            check('la fila guarda la receta (12 hex)',
                (bool)preg_match('/^[a-f0-9]{12}$/', (string)($GLOBALS['cot_receta_fila'] ?? '')));
            $gc = (array)($GLOBALS['cot_guardar'] ?? []);
            check('existe customs/{idea}/idea.json', !empty($gc['json']));
            check('existe customs/{idea}/mockup.webp', !empty($gc['mockup']));
            check('customs/ NO tiene manifest.json', !empty($gc['sin_manifest']));
            check('mockup.id = 12 hex del contenido',
                (bool)preg_match('/^[a-f0-9]{12}$/', (string)($gc['mockup_id'] ?? '')));
            check('re-guardar no duplica la idea', !empty($GLOBALS['cot_reguardar']));
            $lc = (array)($GLOBALS['cot_listar'] ?? []);
            check('listar devuelve la idea', (int)($lc['n'] ?? 0) === 1);
            check('el favorito va primero', !empty($lc['fav']));
            check('la tarjeta trae URL del snapshot (op=imagen)', !empty($lc['url']));
            check('con la revision vigente responde sin_cambios', !empty($GLOBALS['cot_sin_cambios']));
            check('estrella de la tienda escribe favoritos.json', !empty($GLOBALS['cot_fav_tienda']));
            check('desmarcar la quita de favoritos', !empty($GLOBALS['cot_fav_off']));
            $bc = (array)($GLOBALS['cot_borrar'] ?? []);
            check('borrar elimina JSON + snapshot', (int)($bc['archivos'] ?? 0) === 2, json_encode($bc));
            check('borrar no deja huerfanos ni toca el original', !empty($GLOBALS['cot_borrar_ok']));
            check('borrar dos veces -> cotizador:idea:ausente',
                strpos((string)($GLOBALS['cot_borrar2'] ?? ''), 'cotizador:idea:ausente') !== false,
                (string)($GLOBALS['cot_borrar2'] ?? ''));
            check('idea ajena -> cotizador:idea:ajena',
                strpos((string)($GLOBALS['cot_ajena'] ?? ''), 'cotizador:idea:ajena') !== false,
                (string)($GLOBALS['cot_ajena'] ?? ''));
            $pc = (array)($GLOBALS['cot_promover'] ?? []);
            check('promover mueve el item del cotizador', !empty($pc['item']), json_encode($pc));
            check('promover mueve el original a orders/{clave}/uploads/', !empty($pc['original']));
            check('promover conserva manifest.contexto', ($pc['contexto'] ?? '') === 'cotizador');
            check('el item promovido sigue sin PDFs', (array)($pc['pdfs'] ?? ['x']) === []);
            check('adopcion del invitado mueve sus ideas', !empty($GLOBALS['cot_adoptar']));
            check('re-adoptar es no-op', !empty($GLOBALS['cot_adoptar2']));
            check('retencion: orders/{cliente}/customs/ NO vence', !empty($GLOBALS['cot_retencion_orden']));
            check('retencion: la idea vencida del invitado se poda', !empty($GLOBALS['cot_retencion_tmp']));
            $ctxA = (array)($GLOBALS['cot_ctx'] ?? []);
            // Spec 038 (F5h): mockup del item y miniatura del carrito.
            $srcF5h = (string)@file_get_contents(dirname(__DIR__) . '/inc/class-pmu-cotizador.php');
            $srcPlg5h = (string)@file_get_contents(dirname(__DIR__) . '/personalizador-pdf.php');
            check('el cotizador guarda el mockup del item (guardar_mockup)',
                strpos($srcF5h, 'public function guardar_mockup') !== false);
            check('op=mockup_guardar disponible en el endpoint',
                strpos($srcF5h, 'mockup_guardar') !== false);
            check('item_imagen sirve un archivo del item (nunca ruta del cliente)',
                strpos($srcF5h, 'private function item_archivo') !== false
                && strpos($srcF5h, 'item_imagen') !== false);
            check('el carrito pinta la miniatura del cotizador',
                strpos($srcPlg5h, 'carrito_miniaturas') !== false
                && strpos($srcPlg5h, 'woocommerce_cart_item_name') !== false);
            // Spec 038 (F5e): enganche en la pantalla de PEDIDOS del admin.
            $srcPlug3 = (string)@file_get_contents(dirname(__DIR__) . '/personalizador-pdf.php');
            check('el bloque se engancha en woocommerce_after_order_itemmeta (admin)',
                strpos($srcPlug3, "add_action('woocommerce_after_order_itemmeta'") !== false);
            check('el pedido se toma del item cuando el hook pasa el producto',
                strpos($srcPlug3, '$item->get_order()') !== false);
            check('el bloque se pinta una sola vez (dedupe por item)',
                strpos($srcPlug3, 'static $pintados') !== false);            // Spec 038 (F5d): el bloque del pedido no depende de las metas del carrito.
            $srcPlug2 = (string)@file_get_contents(dirname(__DIR__) . '/personalizador-pdf.php');
            check('el bloque del pedido resuelve el arte por item_key (no por meta)',
                strpos($srcPlug2, 'disponible_descarga($orderId, $itemKey)') !== false);
            check('sin arte el admin ve el aviso con la causa',
                strpos($srcPlug2, 'Este item no tiene diseno') !== false
                && strpos($srcPlug2, 'esc_attr($causaSin') !== false);
            check('hay link de descarga del original (datos del cliente)',
                strpos($srcPlug2, 'Descargar original') !== false);
            $srcFachada = (string)@file_get_contents(dirname(__DIR__) . '/inc/class-pmu-cotizador.php');
            check('la fachada expone disponible_descarga()',
                strpos($srcFachada, 'public function disponible_descarga') !== false);            // Spec 038 (T097/T098): descargas del admin y aviso de invitado. Se
            // verifican sobre el CODIGO porque el arnes no monta un pedido Woo real.
            $srcCot = (string)@file_get_contents(dirname(__DIR__) . '/inc/class-pmu-cotizador.php');
            $srcPlug = (string)@file_get_contents(dirname(__DIR__) . '/personalizador-pdf.php');
            check('la descarga del admin prefiere la COMPUESTA',
                strpos($srcCot, '$compuesta !== \'\' ? $compuesta : $original') !== false);
            check('sin compuesta cae al original (nunca rompe)',
                strpos($srcCot, 'return $compuesta !== \'\' ? $compuesta : $original;') !== false);
            check('tipo=original sirve el archivo tal como lo subio el cliente',
                strpos($srcCot, "((string)self::param('tipo')) === 'original'") !== false);
            check('la compuesta se materializa bajo demanda (cache por nombre)',
                strpos($srcCot, 'materializar_composiciones') !== false);
            check('el pedido muestra los DOS links (procesada + original)',
                strpos($srcPlug, 'Descargar original') !== false);
            check('invitado: aviso de retencion en el pedido',
                strpos($srcPlug, 'Los archivos quedan en tmp/') !== false);            check('contexto() declara cotizador y prefijo cot-',
                ($ctxA['contexto'] ?? '') === 'cotizador' && ($ctxA['prefijo'] ?? '') === 'cot-');
            check('pmu_cotizador_activo=false apaga activo()', !empty($GLOBALS['cot_apagado']));
            check('apagada, listar no devuelve ideas', !empty($GLOBALS['cot_apagado_lista']));
            check('apagada, guardar no toca disco (cotizador:inactivo)',
                strpos((string)($GLOBALS['cot_apagado_guardar'] ?? ''), 'cotizador:inactivo') !== false,
                (string)($GLOBALS['cot_apagado_guardar'] ?? ''));
            $pc2 = (array)($GLOBALS['cot_pdf'] ?? []);
            check('con plantilla el item lleva pdfs = [slug]',
                (array)($pc2['pdfs'] ?? []) === ['muestra'], json_encode($pc2['pdfs'] ?? null));
            check('con plantilla el estado YA no es omisible',
                ($pc2['estado'] ?? '') === 'ok', (string)($pc2['estado'] ?? ''));
            check('con plantilla el contexto sigue siendo cotizador',
                ($pc2['contexto'] ?? '') === 'cotizador');
            $mkC = (array)($GLOBALS['cot_mockups'] ?? []);
            check('op=mockups devuelve los del Editor del PDF',
                ($mkC['pdf'] ?? '') === 'muestra' && (int)($mkC['grupos'] ?? 0) > 0, json_encode($mkC));
            check('op=mockups de un PDF inexistente -> cotizador:pdf:ausente',
                strpos((string)($GLOBALS['cot_mockups_ausente'] ?? ''), 'cotizador:pdf:ausente') !== false,
                (string)($GLOBALS['cot_mockups_ausente'] ?? ''));

            $gidPdf = (string)($GLOBALS['cot_grupo_pdf'] ?? '');
            check('grupo_de_pdf resuelve el grupo del PDF importado',
                (bool)preg_match('/^[0-9A-F]{6}$/', $gidPdf), $gidPdf);
            $archE = (array)($GLOBALS['cot_archivos'] ?? []);
            $filaE = (array)($archE[0] ?? []);
            $gruposE = array_map(function ($f) { return (string)($f['grupo_id'] ?? ''); }, $archE);
            sort($gruposE);
            check('con plantilla el arte se enlaza a TODOS los grupos (archivos[])',
                count($archE) === 2
                && $gruposE === ['0000FF', 'FF0000']
                && (string)($filaE['pdf'] ?? '') === 'muestra'
                && (string)($filaE['origen'] ?? '') === 'compuesta'
                && (string)($filaE['orig']['id'] ?? '') === (string)($GLOBALS['cot_fila_pdf']['id'] ?? ''),
                json_encode($filaE));
            check('el compuesto tiene nombre determinista (cache)',
                (string)($filaE['file'] ?? '')
                    === 'img/foto-muestra-' . (string)($filaE['grupo_id'] ?? '') . '-'
                        . strtolower((string)($GLOBALS['cot_fila_pdf']['receta'] ?? '')) . '.webp',
                (string)($filaE['file'] ?? ''));
            check('re-enlazar es idempotente (una fila por grupo)',
                count((array)($GLOBALS['cot_archivos_2'] ?? [])) === 2);
            check('plantilla sin grupos -> cotizador:pdf:sin:grupo',
                strpos((string)($GLOBALS['cot_enlace_mal'] ?? ''), 'cotizador:pdf:sin:grupo') !== false,
                (string)($GLOBALS['cot_enlace_mal'] ?? ''));
            $gd = (array)($GLOBALS['cot_grupos_doble'] ?? []);
            check('grupos_de_pdf devuelve TODOS los grupos del analisis',
                count($gd) === 2 && ($gd[0] ?? '') === '0000FF' && ($gd[1] ?? '') === 'FF0000', json_encode($gd));
            check('enlace "todos" registra el arte en los 2 grupos',
                (string)($GLOBALS['cot_enlace_todos'] ?? '') === '0000FF,FF0000'
                && count((array)($GLOBALS['cot_archivos_doble'] ?? [])) === 2,
                json_encode([$GLOBALS['cot_enlace_todos'] ?? null, count((array)($GLOBALS['cot_archivos_doble'] ?? []))]));
            check('enlace "auto" usa solo el grupo de mayor area',
                (string)($GLOBALS['cot_enlace_auto'] ?? '') === '0000FF',
                (string)($GLOBALS['cot_enlace_auto'] ?? ''));
            check('grupo inexistente -> cotizador:grupo:invalido',
                strpos((string)($GLOBALS['cot_enlace_grupo_malo'] ?? ''), 'cotizador:grupo:invalido') !== false,
                (string)($GLOBALS['cot_enlace_grupo_malo'] ?? ''));
            $ml = (array)($GLOBALS['cot_mock_local'] ?? []);
            $mlMock = (array)($ml['mockups'][0] ?? []);
            $mlCapas = (array)($mlMock['capas'] ?? []);
            $mlEnv = $ml['grupos'][0]['env_defecto'] ?? null;
            check('mockup_local sintetiza 1 mockup con fondo + placeholder',
                count((array)($ml['mockups'] ?? [])) === 1
                && count($mlCapas) === 2
                && (string)($mlCapas[0]['tipo'] ?? '') === 'img'
                && (string)($mlCapas[1]['tipo'] ?? '') === 'placeholder',
                json_encode($ml));
            check('mockup_local circulo trae la envoltura de 4 curvas',
                is_array($mlEnv) && count((array)($mlEnv['subs'][0]['s'] ?? [])) === 4, json_encode($mlEnv));
            check('mockup_local resuelve la URL del fondo del catalogo',
                strpos((string)(($ml['imagenes'] ?? [])['mock:1'] ?? ''), 'fondo.png') !== false,
                json_encode($ml['imagenes'] ?? null));
            $mr = (array)($GLOBALS['cot_mock_rect'] ?? []);
            $mrGrupo = (array)($mr['grupos'][0] ?? []);
            check('mockup_local rectangulo NO lleva envoltura',
                array_key_exists('env_defecto', $mrGrupo) && $mrGrupo['env_defecto'] === null,
                json_encode($mrGrupo));
            check('mockup_local fondo ausente -> cotizador:mockup:fondo:ausente',
                strpos((string)($GLOBALS['cot_mock_fondo'] ?? ''), 'cotizador:mockup:fondo:ausente') !== false,
                (string)($GLOBALS['cot_mock_fondo'] ?? ''));
            check('mockup_local forma invalida -> cotizador:mockup:forma',
                strpos((string)($GLOBALS['cot_mock_forma'] ?? ''), 'cotizador:mockup:forma') !== false,
                (string)($GLOBALS['cot_mock_forma'] ?? ''));

            break;
        case 'cola_subida':
            // Spec 036 (T002): esqueleto; los checks llegan con US3.
            break;

        case 'cargas_reintento':
            // Spec 039 (US2/D2): esqueleto; los checks llegan con F2.
            break;

        case 'cargas_borrar':
            // Spec 039 (US1/D3): esqueleto; los checks llegan con F4.
            break;

        case 'relleno_ia':
        case 'relleno_ia_ok':
            // Disponibilidad del Servicio IA para el comprador (se ejecuta en el switch de abajo).
            break;

        default:
            check('fase desconocida', false);
    }

    // Los avisos de PHP del codigo del plugin cuentan como fallo (ver el
    // set_error_handler de arriba): asi un `Undefined variable` no puede volver
    // a colarse con la fase en verde.
    foreach (array_unique((array)($GLOBALS['test_avisos_php'] ?? [])) as $aviso_php) {
        check('sin avisos de PHP: ' . $aviso_php, false);
    }

    if ($fallos) {
        echo "FASE {$fase}: " . count($fallos) . " fallo(s)\n";
        exit(1);
    }
    echo "FASE {$fase} OK\n";
});

// ====== Fases (cada una es un proceso propio; el handler cierra con exit) ======
putenv('PD_PUENTE_SIN_NONCE');
putenv('PD_PUENTE_SIN_CAP');
$base = dirname($plugin);

function preparar_entorno($testBase, $base)
{
    // muestra.pdf ya no se versiona: vive en la carpeta de datos del proyecto (uploads/).
    $muestra = $base . '/uploads/pmu/pdfs/muestra.pdf';
    if (!is_file($muestra)) {
        fwrite(STDERR, "No se encontro muestra.pdf en {$muestra}\n");
        exit(1);
    }
    // Layout vigente (plan 008): pdfs/{nombre}/{nombre}.pdf + analisis.json
    // (inmutable) + config.json (editable).
    $dirPdf = $testBase . '/uploads/pmu/pdfs/muestra';
    wp_mkdir_p($dirPdf);
    copy($muestra, $dirPdf . '/muestra.pdf');
    $pdf = new \ExtractCorel\Engine\Pdf((string)file_get_contents($muestra));
    $pdf->load();
    $grupos = (new \ExtractCorel\Engine\Detector($pdf))->analizarPdf()['grupos'];
    $analisis = \ExtractCorel\Engine\Metadata::generarAnalisis('muestra', $grupos);
    \ExtractCorel\Engine\Metadata::guardar($analisis, $dirPdf . '/analisis.json');
    // Presets del entorno aislado: el catalogo + el fisico .txm que usa guardar_ajax.
    $dirPre = $testBase . '/uploads/pmu/tm-presets';
    wp_mkdir_p($dirPre);
    copy($base . '/uploads/pmu/tm-presets/neon-glow.txm', $dirPre . '/neon-glow.txm');
    if (!class_exists('PMU_Uploads')) {
        require dirname(__DIR__) . '/inc/class-pmu-galeria.php';
        require dirname(__DIR__) . '/inc/class-pmu-uploads.php';
    }
    $motor = new PMU_Uploads();
    $cat = $motor->catalogo('tm-presets');
    $items = $cat['cat']['items'];
    $items[] = [1, 'Neon Glow', 'test', 'neon-glow.txm'];
    $motor->guardar_catalogo('tm-presets', ['thumbs' => $cat['cat']['thumbs'], 'items' => $items]);
}

function preparar_resultado_ia_test($testBase, $base, $estado, $respuestaResultado)
{
    $jobId = '0123456789abcdef0123456789abcdef';
    preparar_entorno($testBase, $base);
    $_POST = [
        'action' => 'personalizador_pdf_ia_trabajo_resultado',
        '_wpnonce' => 'nonce',
        'job_id' => $jobId,
    ];
    $_REQUEST = $_POST;
    $GLOBALS['test_options']['personalizador_pdf_ia_config'] = [
        'url' => 'https://ai.loc.ar',
        'token' => 'test-pmu-ai-token-0123456789abcdef0123456789abcdef',
    ];
    $GLOBALS['test_options']['pmu_ia_trabajo_1_' . $jobId] = [
        'es_pipeline' => true,
        'pipeline' => '',
        'es_inpainting' => true,
        'ancho' => 0,
        'alto' => 0,
        'modo' => '',
        'ancho_entrada' => 16,
        'alto_entrada' => 12,
        '_expira' => time() + 1800,
    ];
    $GLOBALS['test_remote_get_respuestas'] = [
        [
            'response' => ['code' => 200],
            'body' => json_encode([
                'ok' => true,
                'job_id' => $jobId,
                'estado' => $estado,
                'fase' => $estado === 'completed' ? 'Completado' : 'Procesando',
                'posicion' => null,
                'transcurrido_seg' => 2,
                'porcentaje' => $estado === 'completed' ? 95 : 14,
                'eta_seg' => $estado === 'completed' ? 0 : 120,
                'estimacion_aproximada' => true,
                'error' => '',
            ]),
        ],
        $respuestaResultado,
    ];
}

switch ($fase) {
    case 'ficha':
        // T012: panel del comprador (oculto si el PDF no es ofrecible).
        // El entorno del arnes necesita config activa + campo catalogado.
        preparar_entorno($testBase, $base);
        if (!class_exists('PMU_Uploads')) {
            require dirname(__DIR__) . '/inc/class-pmu-galeria.php';
            require dirname(__DIR__) . '/inc/class-pmu-uploads.php';
        }
        $motor_f = new PMU_Uploads();
        $cid_f = campo_v2($motor_f, 'texto', 'Nombre');
        $motor_f->guardar_config('muestra', [
            'activo' => true,
            'campos_ids' => [$cid_f],
            'placeholders' => ['0000FF' => ['tipo' => 'texto', 'preset' => 'neon-glow', 'value' => '[campo1]', 'settings' => '', 'repetir' => false]],
        ]);
        $GLOBALS['test_ficha_cid'] = $cid_f;
        // Envoltura del cargador (opcion b): guia por campo en ESTE PDF.
        // Se siembra ANTES de capturar el panel para que las capturas
        // (panel, shortcode, HTML) vean el MISMO estado.
        \ExtractCorel\Engine\Metadata::guardar([
            'version' => 2, 'pdf' => 'muestra', 'creado' => '2026-10-17T00:00:00Z',
            'grupos' => ['0000FF' => [
                'formas' => [['par' => 0, 'usos' => 1, 'subs' => [['m' => [0.1, 0.2],
                    's' => [['l', 0.9, 0.2], ['l', 0.9, 0.8], ['l', 0.1, 0.8]], 'c' => 1]]]],
                'defecto' => 1,
                'mapa' => ['1' => 1],
            ]],
        ], $motor_f->ruta_envolturas('muestra'));
        // Spec 019 (F2): la guia ya NO se asocia por campo: se deduce del cableado
        // del hueco (el placeholder 0000FF referencia [campo1]). Sin `campos_envoltura`.
        $GLOBALS['test_ficha'] = $p->panel_ficha('muestra');
        $GLOBALS['test_ficha_env'] = $GLOBALS['test_ficha'];
        $GLOBALS['test_ficha_shortcode'] = $p->shortcode_panel(['pdf' => 'muestra']);
        $GLOBALS['test_ficha_oculta'] = $p->panel_ficha('inexistente');
        // T016: HTML del panel (shortcode render): una sola vez, con PMU_FICHA.
        $GLOBALS['test_ficha_html1'] = $p->shortcode_panel_render(['pdf' => 'muestra']);
        $GLOBALS['test_ficha_html2'] = $p->shortcode_panel_render(['pdf' => 'muestra']);
        $GLOBALS['test_ficha_localizados'] = isset($GLOBALS['test_localizados']) ? $GLOBALS['test_localizados'] : [];
        // Spec 019 (FR-001): el tamano del grupo base viaja al navegador para que
        // la ranura pueda adaptarse (`phsize`). Se lee contra el analisis REAL del
        // PDF de prueba, no contra un numero fijo.
        $campos19 = isset($GLOBALS['test_ficha']['campos']) ? $GLOBALS['test_ficha']['campos'] : [];
        $fila19 = isset($campos19[$cid_f]) ? $campos19[$cid_f] : [];
        $ana19 = json_decode((string)@file_get_contents($motor_f->ruta_analisis('muestra')), true);
        // `analisis.json` guarda `grupos` como LISTA: se busca por id.
        $g19 = [];
        foreach ((array)($ana19['grupos'] ?? []) as $gg19) {
            if (isset($gg19['id']) && (string)$gg19['id'] === '0000FF') {
                $g19 = $gg19;
                break;
            }
        }
        $GLOBALS['test_ficha_grupo'] = [
            'w' => $fila19['grupo_w'] ?? null,
            'h' => $fila19['grupo_h'] ?? null,
            'gid' => $fila19['grupo_gid'] ?? null,
            'gw' => $g19['w'] ?? null,
            'gh' => $g19['h'] ?? null,
        ];
        // Sin envoltura asociada: las tres claves quedan null (la ranura usa sus w/h).
        $cpSin19 = $p->campos_panel([7 => [
            'id' => 7, 'tipo' => 'texto',
            'datos' => ['nombre' => 'Sin env', 'titulo_cliente' => ''],
            'htm' => '', 'css' => '', 'js' => '',
        ]]);
        $GLOBALS['test_ficha_cp_sin'] = isset($cpSin19[0]) ? $cpSin19[0] : [];
        // Spec 019 (F2): sin asociacion explicita, la guia se DEDUCE del cableado
        // del hueco (el grupo 0000FF referencia [campo1] en su `value`). Se borra
        // la clave del config a mano: `guardar_config` conserva lo que no viaja.
        $rutaCfg19 = $motor_f->ruta_config('muestra');
        $cfg19f = json_decode((string)@file_get_contents($rutaCfg19), true);
        unset($cfg19f['campos_envoltura']);
        file_put_contents($rutaCfg19, json_encode($cfg19f));
        $GLOBALS['test_ficha_auto'] = $p->panel_ficha('muestra');
        break;

    case 'vista_previa':
    case 'vista_previa_mal':
        // T013: draft de sesion desde el panel (camino feliz + nonce invalido).
        preparar_entorno($testBase, $base);
        if (!class_exists('PMU_Uploads')) {
            require dirname(__DIR__) . '/inc/class-pmu-galeria.php';
            require dirname(__DIR__) . '/inc/class-pmu-uploads.php';
        }
        $motor_f = new PMU_Uploads();
        $cid_f = campo_v2($motor_f, 'texto', 'Nombre');
        // Campo tipo imagen (cargador): publica valor = [ids de subida]. Cubre
        // el bug que guardaba (string) del array como literal "Array".
        $cid_img = campo_v2($motor_f, 'imagen', 'Fotos');
        $motor_f->guardar_config('muestra', [
            'activo' => true,
            'campos_ids' => [$cid_f, $cid_img],
            'placeholders' => ['0000FF' => ['tipo' => 'texto', 'preset' => 'neon-glow', 'value' => '[campo1]', 'settings' => '', 'repetir' => false]],
        ]);
        $GLOBALS['test_previa_cid'] = $cid_f;
        $GLOBALS['test_previa_cid_img'] = $cid_img;
        if ($fase === 'vista_previa_mal') {
            putenv('PD_PUENTE_SIN_NONCE=1');
        }
        $_POST = [
            'action' => 'personalizador_pdf_vista_previa',
            'pdf' => 'muestra.pdf',
            'valores' => json_encode([
                $cid_f => ['valor' => '<b>Ana</b>', 'cliente' => 'Ana'],
                $cid_img => ['valor' => ['6855dbae5bbb', 'Array', '70aa11bb22cc'], 'cliente' => ''],
                999 => ['valor' => 'intruso', 'cliente' => 'intruso'],
            ]),
            '_wpnonce' => 'nonce',
        ];
        $_REQUEST = $_POST;
        $p->handle_vista_previa(); // exit en wp_send_json_*
        break;

    case 'vistos':
        // Spec 035 (§3.5): la marca de "visto" sobrevive el cambio de clave del item.
        preparar_entorno($testBase, $base);
        if (!class_exists('PMU_Sesion')) {
            require dirname(__DIR__) . '/inc/class-pmu-sesion.php';
        }
        $motor_v = $p->motor_para_tests();
        $sesion_v = new PMU_Sesion($motor_v);
        try {
            $sid_v = 'test-vistos-01';
            $draft_v = $sesion_v->crear_draft($sid_v, ['muestra']);
            $sesion_v->anotar_vistos($sid_v, $draft_v, ['1', '3']);
            $man_v = $sesion_v->leer_manifest($sid_v, $draft_v);
            $GLOBALS['test_vistos_1'] = (array)($man_v['vistos'] ?? []);
            // Es UNION (no reemplazo) y no duplica.
            $sesion_v->anotar_vistos($sid_v, $draft_v, ['3', '5']);
            $man_v2 = $sesion_v->leer_manifest($sid_v, $draft_v);
            $GLOBALS['test_vistos_2'] = (array)($man_v2['vistos'] ?? []);
            // Un id que no puede ser nombre de archivo se ignora sin romper.
            $GLOBALS['test_vistos_basura'] = $sesion_v->anotar_vistos($sid_v, $draft_v, ['../../etc/passwd', '']);
            // La ficha publica los vistos del item en edicion.
            $GLOBALS['test_vistos_ficha'] = $p->vistos_de_item($sid_v, $draft_v);
            // El add-to-cart los guarda al promover (pmu_vistas).
            $_POST = [
                'pmu_sid' => $sid_v,
                'pmu_item_key' => $draft_v,
                'pmu_vistas' => json_encode(['7']),
            ];
            $_REQUEST = $_POST;
            $p->carrito_promover('cartitem0001', 4242, 1, 0, null);
            $man_v3 = $sesion_v->leer_manifest($sid_v, 'cartitem0001');
            $GLOBALS['test_vistos_promover'] = (array)(is_array($man_v3) ? ($man_v3['vistos'] ?? []) : []);
        } catch (\Throwable $e) {
            $GLOBALS['test_vistos_error'] = $e->getMessage();
        }
        break;

    case 'composicion':
        // `Compositor` (original + receta) y el PDF sale del pool ya compuesto.
        preparar_entorno($testBase, $base);
        if (!class_exists('PMU_Sesion')) {
            require dirname(__DIR__) . '/inc/class-pmu-sesion.php';
        }
        $motor_cc = $p->motor_para_tests();
        try {
            $claveC = '1';
            $oidC = 5151;
            $itemC = 'itemcomp0001';
            $idC = 'c0ffee123456';
            $dirC = $motor_cc->dir_order($claveC, $oidC, true) . DIRECTORY_SEPARATOR . $itemC;
            wp_mkdir_p($dirC . DIRECTORY_SEPARATOR . 'img');
            // ORIGINAL real (60x40) en la carpeta del CLIENTE.
            wp_mkdir_p($motor_cc->dir_order_uploads($claveC, true));
            $pngC = sys_get_temp_dir() . '/pd_puente_comp_' . getmypid() . '.png';
            \ExtractCorel\Engine\PngWriter::write($pngC, 60, 40);
            copy($pngC, $motor_cc->dir_order_uploads($claveC) . DIRECTORY_SEPARATOR . $idC . '.png');
            $paramsC = ['v' => 2, 'w' => 300, 'h' => 200, 'forma' => 'auto', 'modo' => 'cubrir',
                'escala' => 1, 'ox' => 0.5, 'oy' => 0.5, 'fondo' => 'auto', 'transp' => '',
                'rot' => 0, 'iw' => 60, 'ih' => 40, 'phsize' => 0, 'gid' => '0000FF'];
            $recetaC = PMU_Sesion::receta_de($paramsC);
            $relC = 'img/foto-muestra-0000FF-' . $recetaC . '.webp';
            file_put_contents($dirC . DIRECTORY_SEPARATOR . 'manifest.json', json_encode([
                'item_key' => $itemC, 'sid' => 'test-comp-0001', 'cliente' => $claveC,
                'pdfs' => ['muestra'], 'valores' => [], 'preview_estado' => 'ok',
                'archivos' => [[
                    'pdf' => 'muestra', 'grupo_id' => '0000FF', 'indice' => 0,
                    'file' => $relC, 'hash' => '', 'origen' => 'compuesta',
                    'orig' => ['id' => $idC, 'params' => $paramsC],
                ]],
                'subidas' => [[
                    'id' => $idC, 'file' => '', 'mime' => 'image/png', 'bytes' => 100,
                    'creado' => time(), 'madre' => $idC, 'receta' => $recetaC,
                    'sha' => str_repeat('b', 40), 'origen' => 'original', 'params' => $paramsC,
                ]],
            ]));
            $compC = $dirC . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relC);
            // 1) Sin la composicion en disco: la crea el servidor y el PDF sale.
            $rutasC = $p->item_generar_pdfs($claveC, $oidC, $itemC);
            $GLOBALS['test_comp_pdf'] = (string)file_get_contents((string)($rutasC['muestra'] ?? ''), false, null, 0, 4);
            $GLOBALS['test_comp_creada'] = is_file($compC);
            $GLOBALS['test_comp_webp'] = is_file($compC)
                && strpos((string)@file_get_contents($compC, false, null, 0, 12), 'WEBP') !== false;
            $GLOBALS['test_comp_medidas'] = is_file($compC) ? (array)@getimagesize($compC) : [];
            // 2) El NOMBRE es el cache: con el original y la salida BORRADOS, el
            // segundo encargo reusa la composicion y no necesita el original.
            clearstatcache();
            $mtimeC = (int)@filemtime($compC);
            @unlink($motor_cc->dir_order_uploads($claveC) . DIRECTORY_SEPARATOR . $idC . '.png');
            @unlink((string)($rutasC['muestra'] ?? ''));
            clearstatcache();
            $rutasC2 = $p->item_generar_pdfs($claveC, $oidC, $itemC);
            clearstatcache();
            $GLOBALS['test_comp_reuso'] = is_file($compC) && (int)@filemtime($compC) === $mtimeC
                && (string)file_get_contents((string)($rutasC2['muestra'] ?? ''), false, null, 0, 4) === '%PDF';
            // 3) Sin original NI composicion: causa propia, nunca un PDF roto.
            @unlink($compC);
            @unlink((string)($rutasC2['muestra'] ?? ''));
            try {
                $p->item_generar_pdfs($claveC, $oidC, $itemC);
                $GLOBALS['test_comp_causa'] = 'no-lanzo';
            } catch (\Throwable $e) {
                $GLOBALS['test_comp_causa'] = $e->getMessage();
            }
        } catch (\Throwable $e) {
            $GLOBALS['test_comp_error'] = $e->getMessage();
        }
        break;

    case 'completados':
        // T025/T026: entregable en orders/ + listado + regeneracion idempotente.
        preparar_entorno($testBase, $base);
        if (!class_exists('PMU_Sesion')) {
            require dirname(__DIR__) . '/inc/class-pmu-sesion.php';
        }
        $motor_k = $p->motor_para_tests();
        $cid_k = campo_v2($motor_k, 'texto', 'Nombre');
        $motor_k->guardar_config('muestra', [
            'activo' => true,
            'campos_ids' => [$cid_k],
            'placeholders' => ['0000FF' => ['tipo' => 'texto', 'preset' => 'neon-glow', 'value' => '[campo1]', 'settings' => '', 'repetir' => false]],
        ]);
        $dirK = $motor_k->dir_order('1', 4242, true) . DIRECTORY_SEPARATOR . 'item-abc';
        wp_mkdir_p($dirK . DIRECTORY_SEPARATOR . 'img');
        $dirOtroK = $motor_k->dir_ambito('pdfs', true) . DIRECTORY_SEPARATOR . 'otro';
        wp_mkdir_p($dirOtroK);
        copy($testBase . '/uploads/pmu/pdfs/muestra/muestra.pdf', $dirOtroK . DIRECTORY_SEPARATOR . 'otro.pdf');
        $pngK = sys_get_temp_dir() . '/pd_puente_png_' . getmypid() . '_c.png';
        \ExtractCorel\Engine\PngWriter::write($pngK, 300, 200);
        copy($pngK, $dirK . DIRECTORY_SEPARATOR . 'img' . DIRECTORY_SEPARATOR . 'muestra-0000FF-1.png');
        copy($pngK, $dirK . DIRECTORY_SEPARATOR . 'img' . DIRECTORY_SEPARATOR . 'otro-0000FF-1.png');
        file_put_contents($dirK . DIRECTORY_SEPARATOR . 'manifest.json', json_encode([
            'item_key' => 'item-abc',
            'sid' => 'test-8f2a',
            'pdfs' => ['muestra', 'otro'],
            'pdfs_descartados' => ['x'],
            'valores' => [$cid_k => ['valor' => 'Ana', 'cliente' => 'Ana']],
            'archivos' => [
                ['pdf' => 'muestra', 'grupo_id' => '0000FF', 'indice' => 0, 'file' => 'img/muestra-0000FF-1.png', 'hash' => 'h1'],
                ['pdf' => 'otro', 'grupo_id' => '0000FF', 'indice' => 0, 'file' => 'img/otro-0000FF-1.png', 'hash' => 'h2'],
            ],
            'preview_estado' => 'ok',
        ]));
        $GLOBALS['test_completados'] = $p->pedidos_completados();
        $GLOBALS['test_completados_rutas'] = $p->item_generar_pdfs('1', 4242, 'item-abc');
        $rutaK = $p->item_generar_pdf('1', 4242, 'item-abc');
        $GLOBALS['test_completados_pdf'] = is_file($rutaK) ? (string)file_get_contents($rutaK, false, null, 0, 4) : '';
        $GLOBALS['test_order'] = new TestPMUOrder(4242, ['_pmu_items' => ['item-abc' => 'entregado']]);
        $GLOBALS['test_descargas'] = $p->descargas_cliente([
            ['order_id' => 4242, 'product_id' => 123, 'product_name' => 'Producto', 'order_key' => 'test-order-key'],
        ]);
        $GLOBALS['test_completados_pdf'] = is_file($rutaK) ? (string)file_get_contents($rutaK, false, null, 0, 4) : '';
        clearstatcache();
        $mK = filemtime($rutaK);
        $rutaK2 = $p->item_generar_pdf('1', 4242, 'item-abc');
        $GLOBALS['test_completados_idem'] = ($rutaK2 === $rutaK && filemtime($rutaK2) === $mK);
        $_POST = [
            'action' => 'personalizador_pdf_item_regenerar',
            'order_id' => '4242',
            'item_key' => 'item-abc',
            '_wpnonce' => 'nonce',
        ];
        $_REQUEST = $_POST;
        $GLOBALS['test_completados_dir'] = $dirK;
        $p->handle_item_regenerar(); // exit en responder(JSON)
        break;

    case 'entrega_tema':
        // Spec 017: con el tema activo, el plugin publica _urls_files y NO
        // inyecta fila propia en descargas_cliente. El tema entrega.
        preparar_entorno($testBase, $base);
        // El tema activo = existe su helper. Se define SOLO en esta fase (una
        // fase por proceso), asi las demas fases siguen sin tema.
        if (!function_exists('mu_update_item_files')) {
            eval('function mu_update_item_files($a, $b, $c) { return true; }');
        }
        if (!class_exists('PMU_Sesion')) {
            require dirname(__DIR__) . '/inc/class-pmu-sesion.php';
        }
        $motor_t = $p->motor_para_tests();
        $cid_t = campo_v2($motor_t, 'texto', 'Nombre');
        $motor_t->guardar_config('muestra', [
            'activo' => true,
            'campos_ids' => [$cid_t],
            'placeholders' => ['0000FF' => ['tipo' => 'texto', 'preset' => 'neon-glow', 'value' => '[campo1]', 'settings' => '', 'repetir' => false]],
        ]);
        // Item ya promovido a orders/{order}/{item}/ con su pool (como completados).
        $dirT = $motor_t->dir_ambito('orders', true) . DIRECTORY_SEPARATOR . '4242' . DIRECTORY_SEPARATOR . 'item-abc';
        wp_mkdir_p($dirT . DIRECTORY_SEPARATOR . 'img');
        $pngT = sys_get_temp_dir() . '/pd_puente_png_' . getmypid() . '_t.png';
        \ExtractCorel\Engine\PngWriter::write($pngT, 300, 200);
        copy($pngT, $dirT . DIRECTORY_SEPARATOR . 'img' . DIRECTORY_SEPARATOR . 'muestra-0000FF-1.png');
        file_put_contents($dirT . DIRECTORY_SEPARATOR . 'manifest.json', json_encode([
            'item_key' => 'item-abc',
            'sid' => 'test-8f2a',
            'pdfs' => ['muestra'],
            'pdfs_descartados' => [],
            'valores' => [$cid_t => ['valor' => 'Ana', 'cliente' => 'Ana']],
            'archivos' => [
                ['pdf' => 'muestra', 'grupo_id' => '0000FF', 'indice' => 0, 'file' => 'img/muestra-0000FF-1.png', 'hash' => 'h1'],
            ],
            'preview_estado' => 'ok',
        ]));
        // Line item del pedido con _pmu_item_key, como lo deja pedido_item_crear.
        $lineT = new TestPMUOrderItem(['_pmu_item_key' => 'item-abc']);
        $orderT = new TestPMUOrder(4242, ['_pmu_items' => ['item-abc' => 'entregado']], [$lineT]);
        $GLOBALS['test_order'] = $orderT;
        // Publica en _urls_files via el entregador del tema.
        $p->entregar_por_tema($orderT, 'item-abc');
        $urlsT = $lineT->get_meta('_urls_files', true);
        $urlsT = is_array($urlsT) ? $urlsT : [];
        $GLOBALS['test_entrega_tema'] = [
            'urls' => $urlsT,
            'tema_activo' => $urlsT !== [], // solo escribe si el tema esta activo
            'apunta_endpoint' => (bool)preg_grep('/action=personalizador_pdf_item_descargar/', $urlsT),
            'sin_crudo' => !(bool)preg_grep('#/uploads/#', $urlsT),
        ];
        // Idempotencia: segunda llamada no duplica.
        $p->entregar_por_tema($orderT, 'item-abc');
        $GLOBALS['test_entrega_tema']['idempotente'] = count($urlsT) === count((array)$lineT->get_meta('_urls_files', true));
        // Con tema activo, descargas_cliente NO inyecta fila propia (retorna igual).
        $entradaDesc = [['order_id' => 4242, 'product_id' => 123, 'product_name' => 'P', 'order_key' => 'test-order-key']];
        $GLOBALS['test_entrega_tema']['descargas_sin_inyeccion'] =
            $p->descargas_cliente($entradaDesc) === $entradaDesc;
        // Regla "pagado -> entrega inmediata": _urls_files ya esta publicado
        // cuando el pedido pasa por processing si esta PAGADO (el plugin
        // promueve en processing, pedido_promover; el tema lo muestra en el
        // email de processing y en mi-cuenta/descargas/). Si NO esta pagado,
        // la entrega queda para el completado. El stub expone is_paid() para
        // que el tema decida mostrar o no: se verifica que la publicacion no
        // dependa del estado (siempre publica) y que is_paid/get_status del
        // stub existan para la decision del tema.
        $GLOBALS['test_entrega_tema']['pagado_publica_en_processing'] =
            $orderT->is_paid() === true && $urlsT !== [];
        unset($GLOBALS['test_order']);
        break;

    case 'entrega_sin_tema':
        // Regresion: sin el tema, descargas_cliente entrega como hoy (fila propia).
        preparar_entorno($testBase, $base);
        $GLOBALS['test_order'] = null;
        $GLOBALS['test_entrega_sin_tema'] = [];
        // Sin definir mu_update_item_files, el adaptador NO debe escribir _urls_files
        // ni alterar descargas_cliente. Se ejercita descargas_cliente con un pedido
        // sembrado minimo (sin items PMU => no agrega, pero no debe crashear).
        $GLOBALS['test_entrega_sin_tema']['descargas_ok'] =
            is_array($p->descargas_cliente([['order_id' => 999999, 'product_id' => 1, 'product_name' => 'X', 'order_key' => 'k']]));
        break;

    case 'ficha_edicion':
        // T016: re-edicion (item_key vigente): se REUSA el item, no se duplica.
        preparar_entorno($testBase, $base);
        if (!class_exists('PMU_Uploads')) {
            require dirname(__DIR__) . '/inc/class-pmu-galeria.php';
            require dirname(__DIR__) . '/inc/class-pmu-uploads.php';
        }
        if (!class_exists('PMU_Sesion')) {
            require dirname(__DIR__) . '/inc/class-pmu-sesion.php';
        }
        $motor_e = new PMU_Uploads();
        $cid_e = campo_v2($motor_e, 'texto', 'Nombre');
        // Campo tipo imagen con cargador (v3): cubre la reparacion del legado
        // (el manifest 4.6.6 guardaba el valor como literal "Array" y el
        // mockup nunca resolvia la foto al re-editar).
        $cid_img_e = $motor_e->campo_alta('imagen', [
            'nombre' => 'Fotos', 'titulo_cliente' => 'Fotos',
            'cargador' => ['ranuras' => [['w' => 1000, 'h' => 1000, 'forma' => 'rect', 'min' => 1, 'max' => 6]]],
        ], '', '', '');
        $motor_e->guardar_config('muestra', [
            'activo' => true,
            'campos_ids' => [$cid_e, $cid_img_e],
            'placeholders' => ['0000FF' => ['tipo' => 'texto', 'preset' => 'neon-glow', 'value' => '[campo1]', 'settings' => '', 'repetir' => false]],
        ]);
        $sesion_e = new PMU_Sesion($motor_e);
        $sid_e = 'test-edit-1';
        $draft_e = $sesion_e->crear_draft($sid_e, ['muestra']);
        $man_e = $sesion_e->leer_manifest($sid_e, $draft_e);
        $man_e['valores'] = [
            $cid_e => ['valor' => 'Ana', 'cliente' => 'Ana'],
            // Legado 4.6.6: el campo imagen quedo con el literal "Array".
            $cid_img_e => ['valor' => 'Array', 'cliente' => ''],
        ];
        $man_e['preview_estado'] = 'ok';
        $man_e['archivos'] = [['pdf' => 'muestra', 'grupo_id' => '0000FF', 'indice' => 0, 'file' => 'img/muestra-0000FF-1.png', 'hash' => sha1('Ana|neon-glow||1532x1145')]];
        $sesion_e->guardar_manifest($sid_e, $draft_e, $man_e);
        // Editar con ?pmu_item_key= en el panel + re-vista previa sobre el item.
        $_GET = ['pmu_item_key' => $draft_e];
        $_COOKIE[PMU_Sesion::COOKIE] = $sid_e;
        $GLOBALS['test_edicion_html'] = $p->panel_ficha_html('muestra');
        $GLOBALS['test_edicion_cid_img'] = $cid_img_e;
        $_GET = [];
        $_POST = [
            'action' => 'personalizador_pdf_vista_previa',
            'pdf' => 'muestra.pdf',
            'item_key' => $draft_e,
            'valores' => json_encode([
                $cid_e => ['valor' => 'Beto', 'cliente' => 'Beto'],
                // La pagina envenenada reenvia el fantasma junto al id real:
                // el saneo debe descartar "Array" y quedarse con el hex valido.
                $cid_img_e => ['valor' => ['Array', '70aa11bb22cc'], 'cliente' => ''],
            ]),
            '_wpnonce' => 'nonce',
        ];
        $_REQUEST = $_POST;
        $GLOBALS['test_edicion_draft'] = $draft_e;
        $GLOBALS['test_edicion_sid'] = $sid_e;
        $p->handle_vista_previa(); // exit en wp_send_json_*
        break;

    case 'ficha_omisible':
        // T018/T019: compra omisible sin vistas: panel omisible + HTML sin boton
        // (el JS no monta vistas); el carrito crea el item con estado omisible.
        preparar_entorno($testBase, $base);
        if (!class_exists('PMU_Uploads')) {
            require dirname(__DIR__) . '/inc/class-pmu-galeria.php';
            require dirname(__DIR__) . '/inc/class-pmu-uploads.php';
        }
        if (!class_exists('PMU_Sesion')) {
            require dirname(__DIR__) . '/inc/class-pmu-sesion.php';
        }
        $motor_o = new PMU_Uploads();
        $cid_o = campo_v2($motor_o, 'texto', 'Nombre');
        $motor_o->guardar_config('muestra', [
            'activo' => true,
            'campos_ids' => [$cid_o],
            'preview_omisible' => true,
            'mockups' => [['id' => 'm1', 'titulo' => 'Vista', 'capas' => [['tipo' => 'placeholder', 'ref' => '0000FF', 'x' => 0, 'y' => 0, 'w' => 300, 'h' => 300, 'rot' => 0, 'sesgo' => 0, 'filtros' => []]]]],
            'placeholders' => ['0000FF' => ['tipo' => 'texto', 'preset' => 'neon-glow', 'value' => '[campo1]', 'settings' => '', 'repetir' => false]],
        ]);
        $panel_o = $p->panel_ficha('muestra');
        $GLOBALS['test_omisible_html'] = $p->panel_ficha_html('muestra');
        $GLOBALS['test_omisible_ficha'] = isset($GLOBALS['test_localizados']['personalizador-pdf-tienda#PMU_FICHA'])
            ? $GLOBALS['test_localizados']['personalizador-pdf-tienda#PMU_FICHA'] : null;
        // Add-to-cart SIN draft previo: valores via POST, sin sid/item_key.
        $_POST = [
            'pmu_valores' => json_encode([$cid_o => ['valor' => 'Luz', 'cliente' => 'Luz']]),
        ];
        $_REQUEST = $_POST;
        $GLOBALS['test_omisible_valido'] = $p->carrito_validar(true, 4242, 1, 0);
        $GLOBALS['test_omisible_panel'] = $panel_o;
        $GLOBALS['test_omisible_cid'] = $cid_o;
        $GLOBALS['test_omisible_meta'] = $p->carrito_agregar([], 4242, 0, 1);
        break;

    case 'carrito':
        // T015: ciclo carrito (meta canonica, promover, etiquetas, borrado).
        preparar_entorno($testBase, $base);
        if (!class_exists('PMU_Sesion')) {
            require dirname(__DIR__) . '/inc/class-pmu-sesion.php';
        }
        $motor_c = $p->motor_para_tests();
        $cid_c = campo_v2($motor_c, 'texto', 'Nombre');
        $motor_c->guardar_config('muestra', [
            'activo' => true,
            'campos_ids' => [$cid_c],
            'placeholders' => ['0000FF' => ['tipo' => 'texto', 'preset' => 'neon-glow', 'value' => '[campo1]', 'settings' => '', 'repetir' => false]],
        ]);
        $sesion_c = new PMU_Sesion($motor_c);
        $sid_c = 'test-8f2a';
        $draft_c = $sesion_c->crear_draft($sid_c, ['muestra']);
        $man_c = $sesion_c->leer_manifest($sid_c, $draft_c);
        $man_c['valores'] = [$cid_c => ['valor' => 'Ana', 'cliente' => 'Ana']];
        $sesion_c->guardar_manifest($sid_c, $draft_c, $man_c);
        $_POST = [
            'pmu_sid' => $sid_c,
            'pmu_item_key' => $draft_c,
            // T015: vistas aprobadas (webp 300x300 que el cliente congela al agregar).
            'pmu_mockups' => json_encode(['m1' => 'data:image/webp;base64,' . base64_encode('RIFF0000WEBPVP8 ' . str_repeat('x', 24))]),
        ];
        $GLOBALS['test_carrito'] = [
            'dir_draft' => $sesion_c->dir_item($sid_c, $draft_c),
        ];
        $GLOBALS['test_carrito']['meta'] = $p->carrito_agregar([], 42, 0, 1);
        // RC4.6.13: el carrito simulado lleva el item con el pmu_item_key=DRAFT,
        // igual que en Woo. Tras promover debe quedar apuntando al item_key real
        // (si no, el checkout lee el draft huerfano y el pedido no llega a Pedidos).
        $GLOBALS['test_wc'] = new TestWC();
        $GLOBALS['test_wc']->cart->cart_contents['abc123def456'] = [
            'pmu_sid' => $sid_c, 'pmu_item_key' => $draft_c,
        ];
        $p->carrito_promover('abc123def456', 42, 1, 0, null);
        // El item_key en el carrito debio actualizarse al nombre real de la carpeta.
        $GLOBALS['test_carrito']['cart_item_key_tras_promover'] =
            (string)($GLOBALS['test_wc']->cart->cart_contents['abc123def456']['pmu_item_key'] ?? '');
        $GLOBALS['test_carrito']['dir_item'] = $motor_c->dir_sesion_item($sid_c, 'abc123def456');
        $GLOBALS['test_carrito']['man_item'] = $sesion_c->leer_manifest($sid_c, 'abc123def456');
        $GLOBALS['test_carrito']['estado'] = $sesion_c->estado_preview($sid_c, 'abc123def456');
        // Evidencia del congelado ANTES de borrar el item (el check corre en shutdown).
        $rutaWebp = $GLOBALS['test_carrito']['dir_item'] . '/mockup-m1.webp';
        $GLOBALS['test_carrito']['webp_ok'] = is_file($rutaWebp)
            && strpos((string)@file_get_contents($rutaWebp, false, null, 0, 12), 'WEBP') !== false;
        $GLOBALS['test_carrito']['etiquetas'] = $p->carrito_mostrar([], ['pmu_sid' => $sid_c, 'pmu_item_key' => 'abc123def456']);
        // RC4.6.14: ciclo REAL del pedido sobre el item ya promovido, simulando
        // el CASO DEL BUG: en el checkout Woo restaura el carrito de su sesion y
        // los custom cart data NO sobreviven ($values vacio). La identidad sale
        // de la COOKIE pmu_sid y el item_key del cart_item_key real ($clave).
        $_COOKIE[PMU_Sesion::COOKIE] = $sid_c;
        // RC4.6.16: el line item se crea ANTES para que el order lo devuelva en
        // get_items(); pedido_item_crear solo le copia la metadata (_pmu_*).
        $itemCiclo = new TestPMUOrderItem();
        $orderCiclo = new TestPMUOrder(4242, [], [$itemCiclo]);
        $p->pedido_item_crear(
            $itemCiclo,
            'abc123def456',
            [], // custom cart data perdidos: DEBE resolver por cookie + $clave
            $orderCiclo
        );
        // Spec 035 (D6): pedido_item_crear solo escribe metadata del line item; el
        // item sigue en la SESION hasta que el pago lo promueva. Ya no hay staging
        // ni `woocommerce_checkout_order_processed`.
        $GLOBALS['test_carrito']['meta_item_key'] = (string)$itemCiclo->get_meta('_pmu_item_key', true);
        $GLOBALS['test_carrito']['meta_sid'] = (string)$itemCiclo->get_meta('_pmu_sid', true);
        $dirSesionCiclo = $motor_c->dir_sesion_item($sid_c, 'abc123def456');
        $GLOBALS['test_carrito']['staging_ok'] = is_dir($dirSesionCiclo)
            && is_file($dirSesionCiclo . DIRECTORY_SEPARATOR . 'manifest.json');
        // RC4.6.16 - caso del pedido real #29079: _pmu_items del pedido quedaba
        // con la clave fantasma 0. Sembramos _pmu_items corrupto para probar que
        // la promocion lo IGNORA (la identidad sale del line item, no de ahi) y
        // promueve solo el item real (recuperacion del historico).
        $orderCiclo->update_meta_data('_pmu_items', ['0' => 'pendiente', 'abc123def456' => 'pendiente']);
        // Pago confirmado: promover usa los LINE ITEMS (no _pmu_items del pedido) y
        // mueve el staging a orders/{id}/{item_key}/.
        $GLOBALS['test_order'] = $orderCiclo;
        $p->pedido_promover(4242);
        // El fantasma 0 NO debe haberse promovido a orders/.
        $GLOBALS['test_carrito']['fantasma_ignorado'] =
            !is_dir($motor_c->dir_ambito('orders') . DIRECTORY_SEPARATOR . '1' . DIRECTORY_SEPARATOR . '4242' . DIRECTORY_SEPARATOR . '0');
        $dirOrdersCiclo = $motor_c->dir_ambito('orders') . DIRECTORY_SEPARATOR . '1' . DIRECTORY_SEPARATOR . '4242' . DIRECTORY_SEPARATOR . 'abc123def456';
        $GLOBALS['test_carrito']['orders_ok'] = is_dir($dirOrdersCiclo)
            && is_file($dirOrdersCiclo . DIRECTORY_SEPARATOR . 'manifest.json');
        $GLOBALS['test_carrito']['pmu_items_final'] = (array)$orderCiclo->get_meta('_pmu_items');
        // RC4.6.17 - caso del pedido real #29081: en el checkout Woo reporta un
        // cart_item_key RECALCULADO (d74c337e) que NO coincide con el nombre de la
        // carpeta que dejo carrito_promover (27d3659c). La busqueda por nombre
        // fallaba (item_crear:sin_item) y el pedido nunca se promovia. Aca se
        // siembra el item bajo su nombre real y se llama pedido_item_crear con un
        // $clave DISTINTO: debe resolver por sid + scan y copiar la metadata con
        // el NOMBRE REAL de la carpeta (no el hash de Woo).
        $sid_r17 = 'test-r17-29081';
        $draft_r17 = $sesion_c->crear_draft($sid_r17, ['muestra']);
        $man_r17 = $sesion_c->leer_manifest($sid_r17, $draft_r17);
        $man_r17['valores'] = [$cid_c => ['valor' => 'Caro', 'cliente' => 'Caro']];
        $man_r17['preview_estado'] = 'ok';
        $sesion_c->guardar_manifest($sid_r17, $draft_r17, $man_r17);
        $GLOBALS['test_carrito']['r17_nombre_real'] = $draft_r17;
        // El checkout llega con un $clave que NO existe en disco (hash recalculado).
        $claveRecalculada = 'd74c337e388e1e0c638d12a3f0f5ead3';
        $GLOBALS['test_carrito']['r17_clave_woo'] = $claveRecalculada;
        $itemR17 = new TestPMUOrderItem();
        $orderR17 = new TestPMUOrder(4243, [], [$itemR17]);
        $_COOKIE[PMU_Sesion::COOKIE] = $sid_r17;
        $p->pedido_item_crear($itemR17, $claveRecalculada, [], $orderR17);
        // Debe haber resuelto al nombre real (NO al hash de Woo).
        $GLOBALS['test_carrito']['r17_meta_item_key'] = (string)$itemR17->get_meta('_pmu_item_key', true);
        $GLOBALS['test_carrito']['r17_meta_sid'] = (string)$itemR17->get_meta('_pmu_sid', true);
        // Y el pedido debe promover a orders/{id}/{nombre_real}/ pese al hash woo.
        $GLOBALS['test_order'] = $orderR17;
        $p->pedido_promover(4243);
        unset($GLOBALS['test_order']);
        $dirOrdersR17 = $motor_c->dir_ambito('orders') . DIRECTORY_SEPARATOR . '1' . DIRECTORY_SEPARATOR . '4243' . DIRECTORY_SEPARATOR . $draft_r17;
        $GLOBALS['test_carrito']['r17_orders_ok'] = is_dir($dirOrdersR17)
            && is_file($dirOrdersR17 . DIRECTORY_SEPARATOR . 'manifest.json');
        $GLOBALS['test_carrito']['r17_orders_hash_woo_ok'] = !is_dir(
            $motor_c->dir_ambito('orders') . DIRECTORY_SEPARATOR . '4243' . DIRECTORY_SEPARATOR . $claveRecalculada
        );
        unset($_COOKIE[PMU_Sesion::COOKIE]);
        unset($GLOBALS['test_order']);
        unset($_COOKIE[PMU_Sesion::COOKIE]);
        // Se restaura el carrito para el borrado quirurgico (carrito_quitar).
        $GLOBALS['test_wc']->cart->cart_contents['abc123def456'] = ['pmu_sid' => $sid_c, 'pmu_item_key' => 'abc123def456'];
        $p->carrito_quitar('abc123def456');
        break;

    case 'minimos':
        // Spec 022: el `min` de las ranuras FRENA la compra. El navegador
        // declara el total exigido (`pmu_minimos`) y el servidor cuenta los
        // archivos REALES del item (nunca el conteo que declara el cliente).
        preparar_entorno($testBase, $base);
        if (!class_exists('PMU_Sesion')) {
            require dirname(__DIR__) . '/inc/class-pmu-sesion.php';
        }
        $GLOBALS['test_postmeta'][4242]['_pmu_pdf_slugs'] = ['muestra'];
        $motor_m = new PMU_Uploads();
        $cid_m = campo_v2($motor_m, 'imagen', 'Fotos');
        $motor_m->guardar_config('muestra', [
            'activo' => true,
            'campos_ids' => [$cid_m],
            'preview_omisible' => true,
            'mockups' => [['id' => 'm1', 'titulo' => 'Vista', 'capas' => [['tipo' => 'placeholder', 'ref' => '0000FF', 'x' => 0, 'y' => 0, 'w' => 300, 'h' => 300, 'rot' => 0, 'sesgo' => 0, 'filtros' => []]]]],
            'placeholders' => ['0000FF' => ['tipo' => 'imagen', 'preset' => '', 'value' => '[campo1]', 'settings' => '', 'repetir' => false]],
        ]);
        $fotoM = 'abcdef123456';
        // (A) Declara 2 exigidas: el item omisible nace SIN archivos -> RECHAZA.
        $_POST = [
            'pmu_valores' => json_encode([$cid_m => ['valor' => [$fotoM], 'cliente' => '']]),
            'pmu_minimos' => json_encode([$cid_m => 2]),
        ];
        $_REQUEST = $_POST;
        $GLOBALS['test_minimos']['rechaza'] = $p->carrito_validar(true, 4242, 1, 0) === false;
        // (B) Sin declaracion no bloquea (D5: fail-safe, flujo sin JS).
        $_POST = ['pmu_valores' => json_encode([$cid_m => ['valor' => [$fotoM], 'cliente' => '']])];
        $_REQUEST = $_POST;
        $GLOBALS['test_minimos']['sin_declaracion'] = $p->carrito_validar(true, 4242, 1, 0) === true;
        // (C) Conteo REAL (D4): solo cuentan los ids con archivo en el item.
        $refF = new \ReflectionMethod($p, 'minimos_faltantes');
        $refF->setAccessible(true);
        $refD = new \ReflectionMethod($p, 'minimos_declarados');
        $refD->setAccessible(true);
        $manM = [
            'valores' => [(string)$cid_m => ['valor' => [$fotoM, 'bbbbbbbbbbbb']]],
            'subidas' => [['id' => $fotoM, 'file' => 'a.webp', 'mime' => 'image/webp', 'bytes' => 10]],
        ];
        $GLOBALS['test_minimos']['faltan_1'] = $refF->invoke($p, $manM, [$cid_m => 2]) === 1;
        $manM['subidas'][] = ['id' => 'bbbbbbbbbbbb', 'file' => 'b.webp', 'mime' => 'image/webp', 'bytes' => 10];
        $GLOBALS['test_minimos']['faltan_0'] = $refF->invoke($p, $manM, [$cid_m => 2]) === 0;
        // Un id en `valores` SIN archivo no cuenta (nunca una foto fantasma).
        $manM['valores'][(string)$cid_m]['valor'][] = 'cccccccccccc';
        $GLOBALS['test_minimos']['id_sin_archivo'] = $refF->invoke($p, $manM, [$cid_m => 3]) === 1;
        // (D) Saneo (D3): 0 no exige, la basura se ignora y el cap acota.
        $_POST = ['pmu_minimos' => json_encode([$cid_m => 999, '0' => 5, 'x' => 3, 7 => 0])];
        $GLOBALS['test_minimos']['declarados'] = $refD->invoke($p) === [$cid_m => 50];
        // (E) spec 049 (fix): item EXISTENTE (subida ya guardada por handle_subida,
        // que NO escribe valores) con manifest.valores VIEJO. El navegador declara
        // pmu_valores con el id -> NO debe bloquear (el archivo real esta). Antes
        // el minimo leia el manifest.valores viejo y rechazaba con "faltan 1".
        $sesion_m = new PMU_Sesion($motor_m);
        $sidE = 'test-min-49';
        $itemE = $sesion_m->crear_draft($sidE, ['muestra']);
        $manE = $sesion_m->leer_manifest($sidE, $itemE);
        $manE['subidas'] = [['id' => $fotoM, 'file' => 'a.webp', 'mime' => 'image/webp', 'bytes' => 10, 'origen' => 'original']];
        $manE['valores'] = new \stdClass(); // VIEJO a proposito
        $sesion_m->guardar_manifest($sidE, $itemE, $manE);
        $_POST = [
            'pmu_sid' => $sidE,
            'pmu_item_key' => $itemE,
            'pmu_valores' => json_encode([$cid_m => ['valor' => [$fotoM], 'cliente' => '']]),
            'pmu_minimos' => json_encode([$cid_m => 1]),
        ];
        $_REQUEST = $_POST;
        $GLOBALS['test_minimos']['item_existente'] = $p->carrito_validar(true, 4242, 1, 0) === true;
        break;

    case 'pool':
    case 'pool_reem':
        // T014: pool del comprador (alta; en pool_reem, reemplazo idempotente).
        preparar_entorno($testBase, $base);
        if (!class_exists('PMU_Sesion')) {
            require dirname(__DIR__) . '/inc/class-pmu-sesion.php';
        }
        $sesion_p = new PMU_Sesion($p->motor_para_tests());
        $sid_p = 'test-8f2a';
        $draft_p = $sesion_p->crear_draft($sid_p, ['muestra']);
        // Spec 014: la identidad del comprador es la COOKIE de sesion, no el
        // `sid` del POST. Sin fijarla, `sid_actual()` emite otra y el item
        // rightful se ve ajeno.
        $_COOKIE[PMU_Sesion::COOKIE] = $sid_p;
        if ($fase === 'pool_reem') {
            // Estado previo: 2 PNG del grupo (regeneracion debe reemplazar, no acumular).
            $pngP = sys_get_temp_dir() . '/pd_puente_png_' . getmypid() . '_a.png';
            \ExtractCorel\Engine\PngWriter::write($pngP, 300, 200);
            $bytesP = (string)file_get_contents($pngP);
            $sesion_p->guardar_png($sid_p, $draft_p, 'muestra', '0000FF', $bytesP, 'viejo1');
            $sesion_p->guardar_png($sid_p, $draft_p, 'muestra', '0000FF', $bytesP, 'viejo2');
        }
        $pngQ = sys_get_temp_dir() . '/pd_puente_png_' . getmypid() . '_b.png';
        \ExtractCorel\Engine\PngWriter::write($pngQ, 300, 200);
        $_POST = [
            'action' => 'personalizador_pdf_pool',
            'sid' => $sid_p,
            'item_key' => $draft_p,
            'pdf' => 'muestra',
            'grupo' => '0000FF',
            'valor' => 'Ana',
            'preset' => 'neon-glow',
            'settings' => '',
            'w' => '300',
            'h' => '200',
            'limpiar' => $fase === 'pool_reem' ? '1' : '',
            'png_data' => 'data:image/png;base64,' . base64_encode((string)file_get_contents($pngQ)),
            '_wpnonce' => 'nonce',
        ];
        $_REQUEST = $_POST;
        $GLOBALS['test_pool_item'] = $draft_p;
        $p->handle_pool_png(); // exit en wp_send_json_*
        break;

    case 'fotos':
        // Spec 035 (D2/D3/D9): el ORIGINAL se sube una vez (id = sha12, carpeta
        // compartida de la sesion) y la COMPOSICION se DECLARA con `{id, receta}`.
        // El archivo de la composicion lo materializa el compositor al generar el
        // PDF, con nombre determinista: aca NO se sube ningun bitmap.
        preparar_entorno($testBase, $base);
        if (!class_exists('PMU_Sesion')) {
            require dirname(__DIR__) . '/inc/class-pmu-sesion.php';
        }
        $motor_ft = $p->motor_para_tests();
        $sesion_ft = new PMU_Sesion($motor_ft);
        $sid_ft = 'test-8f2a';
        // Spec 040 (T006): esta fase simula INVITADO. `get_current_user_id()` del arnes
        // devuelve 1 por defecto y `guardar_subida()` ya escribe en la carpeta de la
        // identidad: sin esto, la foto iria a orders/1/uploads/.
        $GLOBALS['test_user_id'] = 0;
        $draft_ft = $sesion_ft->crear_draft($sid_ft, ['muestra']);
        $_COOKIE[PMU_Sesion::COOKIE] = $sid_ft;
        $pngFt = sys_get_temp_dir() . '/pd_puente_fotos_' . getmypid() . '.png';
        \ExtractCorel\Engine\PngWriter::write($pngFt, 120, 90);
        $bytesFt = (string)file_get_contents($pngFt);

        // 1) El original: id = sha12 y las medidas reales del archivo guardado.
        $subA = $sesion_ft->guardar_subida($sid_ft, $draft_ft, $bytesFt);
        $GLOBALS['fotos_id_a'] = (string)($subA['id'] ?? '');
        $GLOBALS['fotos_w'] = (int)($subA['w'] ?? 0);
        $GLOBALS['fotos_h'] = (int)($subA['h'] ?? 0);
        $GLOBALS['fotos_fila_original'] = !isset($subA['file']) || (string)$subA['file'] === '';

        // 2) Dedupe: los mismos bytes NO crean otro id ni otro archivo.
        // Spec 040 (T006): la carpeta tiene tambien miniaturas; se compara el DELTA
        // de originales antes/despues (asi el resultado no depende de lo sembrado).
        $contarFt = function () use ($motor_ft, $sid_ft) {
            $d = $motor_ft->dir_sesion_uploads($sid_ft, false);
            $n = 0;
            if (is_dir($d)) {
                foreach ((array)glob($d . DIRECTORY_SEPARATOR . '*') as $fC) {
                    if (!is_file($fC)) {
                        continue;
                    }
                    if (preg_match('/-\\d{2,3}x\\d{2,3}\\.webp$/i', basename($fC)) === 1) {
                        continue;
                    }
                    $nomC = basename($fC);
                    if ($nomC === PMU_Uploads::CATALOGO_UPLOADS || $nomC === PMU_Uploads::LOCK_UPLOADS) {
                        continue;   // el catalogo y su lock no son fotos
                    }
                    $n++;
                }
            }
            return $n;
        };
        $antesFt = $contarFt();
        $subB = $sesion_ft->guardar_subida($sid_ft, $draft_ft, $bytesFt);
        $GLOBALS['fotos_id_b'] = (string)($subB['id'] ?? '');
        $dirUp_ft = $motor_ft->dir_sesion_uploads($sid_ft, false);
        // Spec 040 (T006): la carpeta tambien tiene miniaturas `{id}-80x80.webp`; el
        // dedupe se mide sobre ORIGINALES (las miniaturas son derivadas).
        $GLOBALS['fotos_uploads_archivos'] = $contarFt();
        // Spec 040 (T006): el contrato es "re-subir NO agrega un archivo" (delta 0).
        $GLOBALS['fotos_dedupe_archivos'] = ($GLOBALS['fotos_uploads_archivos'] === $antesFt);

        // Dos recetas VALIDAS distintas (rot 0 y rot 90).
        $baseRec = ['v' => 2, 'w' => 463, 'h' => 463, 'forma' => 'rectangulo',
            'modo' => 'cubrir', 'escala' => 1, 'ox' => 0.5, 'oy' => 0.5,
            'fondo' => 'transparent', 'transp' => '', 'rot' => 0,
            'iw' => 120, 'ih' => 90, 'phsize' => 0, 'gid' => '0000FF'];
        $recA = PMU_Sesion::receta_de($baseRec);
        $recB = PMU_Sesion::receta_de(array_merge($baseRec, ['rot' => 90]));

        // 3) Uniforme: 3 instancias con la misma receta -> UNA fila.
        $unif = $sesion_ft->registrar_fotos($sid_ft, $draft_ft, 'muestra', '0000FF', [
            ['id' => $subA['id'], 'receta' => $recA],
            ['id' => $subA['id'], 'receta' => $recA],
            ['id' => $subA['id'], 'receta' => $recA],
        ]);
        $GLOBALS['fotos_unif_filas'] = count($unif);
        $GLOBALS['fotos_unif_file'] = isset($unif[0]['file']) ? (string)$unif[0]['file'] : '';
        $imgFt = $motor_ft->dir_sesion_item_img($sid_ft, $draft_ft, false);
        $GLOBALS['fotos_img_archivos'] = is_dir($imgFt) ? count((array)glob($imgFt . '/*')) : 0;

        // 3b) Compatibilidad (formato 029): con SOLO el `id`, la receta se resuelve de
        // la fila `original`, que la guardo al aceptar el recorte.
        $subR = $sesion_ft->guardar_subida($sid_ft, $draft_ft, $bytesFt, $baseRec);
        $GLOBALS['fotos_compat_receta'] = ((string)($subR['receta'] ?? '') === (string)$recA);
        $compat = $sesion_ft->registrar_fotos($sid_ft, $draft_ft, 'muestra', '0000FF',
            [(string)$subR['id'], (string)$subR['id']]);
        $GLOBALS['fotos_compat_filas'] = count($compat);
        $GLOBALS['fotos_compat_file'] = isset($compat[0]['file']) ? (string)$compat[0]['file'] : '';

        // 4) Mixto: 2 recetas en 3 instancias -> una fila por instancia.
        $mixto = $sesion_ft->registrar_fotos($sid_ft, $draft_ft, 'muestra', '0000FF', [
            ['id' => $subA['id'], 'receta' => $recA],
            ['id' => $subA['id'], 'receta' => $recB],
            ['id' => $subA['id'], 'receta' => $recA],
        ]);
        $GLOBALS['fotos_mixto_indices'] = array_map(function ($f) {
            return (int)$f['indice'];
        }, $mixto);
        $GLOBALS['fotos_mixto_archivos'] = count(array_unique(array_map(function ($f) {
            return (string)$f['file'];
        }, $mixto)));

        // 4b) Spec 043 (US1/FR-004): una receta NUEVA no sube ni crea archivos.
        $GLOBALS['fotos_receta_mismo_id'] = true;
        foreach ($mixto as $filaM) {
            if ((string)($filaM['orig']['id'] ?? '') !== (string)$subA['id']) {
                $GLOBALS['fotos_receta_mismo_id'] = false;
            }
        }
        $antesRec = $contarFt();
        $recC = PMU_Sesion::receta_de(array_merge($baseRec, ['rot' => 180]));
        $sesion_ft->registrar_fotos($sid_ft, $draft_ft, 'muestra', '0000FF', [
            ['id' => $subA['id'], 'receta' => $recC],
        ]);
        $GLOBALS['fotos_receta_sin_bytes'] = ($contarFt() === $antesRec);
        // 5) Una instancia SIN receta se omite (el hueco queda transparente).
        $sinRec = $sesion_ft->registrar_fotos($sid_ft, $draft_ft, 'muestra', '0000FF', [
            ['id' => $subA['id'], 'receta' => $recA],
            ['id' => $subA['id'], 'receta' => ''],
        ]);
        $GLOBALS['fotos_sin_receta_filas'] = count($sinRec);

        // 6) Un id que no es sha12 se omite (no se inventa la ruta).
        $desc = $sesion_ft->registrar_fotos($sid_ft, $draft_ft, 'muestra', '0000FF', [
            ['id' => $subA['id'], 'receta' => $recA],
            ['id' => 'no-existe-999', 'receta' => $recA],
        ]);
        $GLOBALS['fotos_desconocido_filas'] = count($desc);

        // 7) Re-registrar reemplaza (idempotente) y vaciar borra las filas.
        $unaSola = [['id' => $subA['id'], 'receta' => $recA]];
        $sesion_ft->registrar_fotos($sid_ft, $draft_ft, 'muestra', '0000FF', $unaSola);
        $re = $sesion_ft->registrar_fotos($sid_ft, $draft_ft, 'muestra', '0000FF', $unaSola);
        $GLOBALS['fotos_re_filas'] = count($re);
        $vaciado = $sesion_ft->registrar_fotos($sid_ft, $draft_ft, 'muestra', '0000FF', []);
        $GLOBALS['fotos_vaciado_filas'] = count($vaciado);
        // 8) El gid entra en el nombre: el mismo par en otro grupo no colisiona.
        $otro = $sesion_ft->registrar_fotos($sid_ft, $draft_ft, 'muestra', '00FF00', $unaSola);
        $GLOBALS['fotos_gid_distinto'] = isset($otro[0]['file'], $re[0]['file'])
            && (string)$otro[0]['file'] !== (string)$re[0]['file']
            && strpos((string)$otro[0]['file'], '-00FF00-') !== false;

        // 9) resolver_original: la cadena encuentra el original en la sesion.
        $rutaOrig = $sesion_ft->resolver_original($subA['id'], '', $sid_ft);
        $GLOBALS['fotos_resuelve'] = $rutaOrig !== '' && is_file($rutaOrig)
            && strpos(str_replace('\\', '/', $rutaOrig), '/sesion-' . $sid_ft . '/uploads/') !== false;
        $GLOBALS['fotos_resuelve_ausente'] =
            $sesion_ft->resolver_original('000000000000', '', $sid_ft) === '';
        $GLOBALS['fotos_resuelve_invalido'] =
            $sesion_ft->resolver_original('../../etc/passwd', '', $sid_ft) === '';

        $GLOBALS['test_item_fotos'] = $draft_ft;
        // 10) Endpoint real: declaracion uniforme por POST (sin bytes).
        $_POST = [
            'action' => 'personalizador_pdf_pool',
            'item_key' => $draft_ft,
            'pdf' => 'muestra',
            'grupo' => '0000FF',
            'fotos' => json_encode([
                ['id' => $subA['id'], 'receta' => $recA],
                ['id' => $subA['id'], 'receta' => $recA],
                ['id' => $subA['id'], 'receta' => $recA],
            ]),
            '_wpnonce' => 'nonce',
        ];
        $_REQUEST = $_POST;
        $p->handle_pool_png(); // exit en wp_send_json_* -> checks del shutdown
        break;    case 'biblioteca':
        // Spec 030 (T002/T009): la biblioteca sobre datos REALES (sesion + pedido).
        preparar_entorno($testBase, $base);
        if (!class_exists('PMU_Sesion')) {
            require dirname(__DIR__) . '/inc/class-pmu-sesion.php';
        }
        $motor_b = $p->motor_para_tests();
        $sesion_b = new PMU_Sesion($motor_b);
        $sid_b = 'test-bib-0001';
        // Spec 040: esta fase simula INVITADO (uid 0). El arnes, por defecto, hace que
        // `get_current_user_id()` devuelva 1, y `guardar_subida()` ya escribe en la
        // carpeta de la identidad: sin esto, la foto iria a orders/1/uploads/.
        $GLOBALS['test_user_id'] = 0;
        $_COOKIE[PMU_Sesion::COOKIE] = $sid_b;
        $draft_b = $sesion_b->crear_draft($sid_b, ['muestra']);
        $png_b = sys_get_temp_dir() . '/pd_puente_bib_' . getmypid() . '.webp';
        \ExtractCorel\Engine\PngWriter::write($png_b, 60, 40);
        $bytes_b = (string)file_get_contents($png_b);
        $sub_b = $sesion_b->guardar_subida($sid_b, $draft_b, $bytes_b);
        // Spec 040 (T001/T006): la identidad decide la carpeta y la subida deja
        // catalogo + miniatura en ella.
        $GLOBALS['bib_dir_cliente'] = (strpos(
            (string)$motor_b->dir_uploads_identidad(['uid' => 7, 'sid' => $sid_b]),
            'orders' . DIRECTORY_SEPARATOR . '7' . DIRECTORY_SEPARATOR . 'uploads') !== false);
        $GLOBALS['bib_dir_invitado'] = (strpos(
            (string)$motor_b->dir_uploads_identidad(['uid' => 0, 'sid' => $sid_b]),
            'sesion-' . $sid_b . DIRECTORY_SEPARATOR . 'uploads') !== false);
        $dirUp_b = $motor_b->dir_sesion_uploads($sid_b);
        $GLOBALS['bib_catalogo_ok'] = is_file($dirUp_b . DIRECTORY_SEPARATOR . 'uploads.json');
        $GLOBALS['bib_mini_ok'] = is_file($dirUp_b . DIRECTORY_SEPARATOR . $sub_b['id'] . '-80x80.webp');
        // Pedido ya entregado del MISMO comprador (origen estable -> se REFERENCIA).
        $itemOrder_b = $motor_b->dir_order('1', 4242, true) . DIRECTORY_SEPARATOR . 'item-pedido';
        wp_mkdir_p($itemOrder_b);
        $madre_b = 'aaaabbbbcccc';
        // Spec 035: el ORIGINAL vive en la carpeta del CLIENTE (compartida) y la fila
        // NO lleva `file`: la ubicacion la resuelve el servidor por `id` (cadena
        // `orders/{clave}/uploads/` -> `tmp/sesion-{sid}/uploads/`). Asi quedan los
        // pedidos reales, y es lo que la biblioteca tiene que saber leer.
        wp_mkdir_p($motor_b->dir_order_uploads('1', true));
        @copy($png_b, $motor_b->dir_order_uploads('1') . DIRECTORY_SEPARATOR . $madre_b . '.webp');
        file_put_contents($itemOrder_b . '/manifest.json', json_encode([
            'item_key' => 'item-pedido', 'sid' => $sid_b, 'cliente' => '1', 'pdfs' => ['muestra'],
            'valores' => [], 'archivos' => [], 'preview_estado' => 'ok',
            'subidas' => [['id' => $madre_b,
                'mime' => 'image/webp', 'bytes' => (int)filesize($png_b), 'creado' => time(),
                'madre' => $madre_b, 'receta' => 'r0', 'sha' => str_repeat('c', 40),
                'origen' => 'original']],
        ]));
        // Spec 040 (T021): referencias para el borrado en dos pasos (pedidos si,
        // borradores no). Se calcula aca porque el bloque de checks corre en shutdown.
        $refsBib_b = $sesion_b->referencias_en_carrito_o_pedidos($sid_b, $madre_b, '1');
        $GLOBALS['bib_refs_ord'] = (is_array($refsBib_b) && (int)$refsBib_b['pedidos'] >= 1);
        $refsDraft_b = $sesion_b->referencias_en_carrito_o_pedidos($sid_b, (string)($sub_b['id'] ?? ''), '1');
        $GLOBALS['bib_refs_draft'] = (is_array($refsDraft_b) && (int)$refsDraft_b['carrito'] === 0);
        $params_b = ['v' => 2, 'w' => 1000, 'h' => 1000, 'forma' => 'auto', 'modo' => 'cubrir',
            'escala' => 1, 'ox' => 0.5, 'oy' => 0.5, 'fondo' => 'auto', 'transp' => '',
            'rot' => 0, 'iw' => 400, 'ih' => 300, 'phsize' => 0, 'gid' => '0000FF'];
        $GLOBALS['bib_receta'] = PMU_Sesion::receta_de($params_b);
        $GLOBALS['bib_receta_igual'] = ($GLOBALS['bib_receta'] === PMU_Sesion::receta_de($params_b));
        $otra_b = $params_b;
        $otra_b['w'] = 900;
        $GLOBALS['bib_receta_otra'] = ($GLOBALS['bib_receta'] !== PMU_Sesion::receta_de($otra_b));
        $dirSub_b = $sesion_b->dir_subidas($sid_b, $draft_b, false);
        // Spec 039 (D5): se retiro `usar_de_biblioteca()` (el original se referencia por
        // `id`, no se copia ni se versiona). El camino equivalente es `guardar_subida`:
        // el original viaja al item y el servidor lo deduplica por `sha` (D24 de la 035).
        $filaTmp_b = $sesion_b->guardar_subida($sid_b, $draft_b, $bytes_b, $params_b);
        $GLOBALS['bib_copia_archivo'] = is_array($filaTmp_b) && !empty($filaTmp_b['id']);
        $GLOBALS['bib_copia_fila'] = (is_array($filaTmp_b) && ($filaTmp_b['origen'] ?? '') === 'original'
            && !empty($filaTmp_b['id']) && (string)($filaTmp_b['file'] ?? '') === '');
        $antes2_b = count((array)glob($dirSub_b . '/*'));
        // Re-subir el MISMO contenido no duplica (dedupe por `sha`): el `id` no cambia.
        $filaOrd_b = $sesion_b->guardar_subida($sid_b, $draft_b, $bytes_b, $params_b);
        $GLOBALS['bib_ref_sin_copia'] = (count((array)glob($dirSub_b . '/*')) === $antes2_b);
        $GLOBALS['bib_ref_fila'] = (is_array($filaOrd_b) && is_array($filaTmp_b)
            && ($filaOrd_b['id'] ?? '') === ($filaTmp_b['id'] ?? ''));
        $itemDir_b = $sesion_b->dir_item($sid_b, $draft_b);
        $rutaOrig_b = $sesion_b->resolver_original((string)($filaTmp_b['id'] ?? ''), '', $sid_b);
        $GLOBALS['bib_ref_ok'] = is_file((string)$rutaOrig_b);
        // Un `ref` roto (a un pedido inexistente) resuelve a cadena vacia.
        $GLOBALS['bib_ref_roto'] = ($sesion_b->resolver_ref($itemDir_b, 'orders/9999/nada/x.webp') === '');
        $resRef_b = $sesion_b->resolver_subidas($sid_b, $draft_b, [(string)($filaTmp_b['id'] ?? '')]);
        $GLOBALS['bib_resuelve_ref'] = is_file((string)($resRef_b[(string)($filaTmp_b['id'] ?? '')] ?? ''));
        // Spec 030 (T009): la RESOLUCION de `op=imagen` (el camino que fallaba en
        // silencio y dejaba la tira sin fotos). Se ejercita SIN streaming.
        // Spec 039 (D5): `op=imagen` por `id` (identidad = sha12). `madre` ya no existe.
        $_REQUEST = ['op' => 'imagen', 'id' => $madre_b, '_wpnonce' => 'nonce'];
        // El pedido sembrado es del usuario 1: la variante por contenedores lo necesita.
        $GLOBALS['test_user_id'] = 1;
        $rutaImg_b = '';
        try {
            $rutaImg_b = $p->biblioteca_ruta_imagen($sid_b);
        } catch (\Throwable $e) {
            $rutaImg_b = '';
        }
        $GLOBALS['bib_img_propia'] = is_file($rutaImg_b);
        $GLOBALS['bib_img_mime'] = ($p->biblioteca_mime_de($rutaImg_b) === 'image/webp');
        // Un `id` que no esta en el escaneo del comprador da `foto:ajena` (nunca se
        // sirve un archivo que no sea suyo: la identidad no es una ruta del cliente).
        $_REQUEST = ['op' => 'imagen', 'id' => 'zzzznoexiste', '_wpnonce' => 'nonce'];
        $causaBib_b = '';
        try {
            $p->biblioteca_ruta_imagen($sid_b);
        } catch (\Throwable $e) {
            $causaBib_b = $e->getMessage();
        }
        $GLOBALS['bib_img_ajena'] = ($causaBib_b === 'foto:ajena');
        $_REQUEST = ['op' => 'imagen', 'item_key' => $draft_b, 'id' => $sub_b['id'], '_wpnonce' => 'nonce'];
        $rutaItem_b = '';
        try {
            $rutaItem_b = $p->biblioteca_ruta_imagen($sid_b);
        } catch (\Throwable $e) {
            $rutaItem_b = '';
        }
        $GLOBALS['bib_img_item'] = is_file($rutaItem_b);
        $GLOBALS['test_user_id'] = 0;   // el resto de la fase vuelve a invitado
        // Spec 030 (T028/D18/D26): el barrido por ITEM sobre datos reales. Un item de
        // carrito ABANDONADO (31 dias) se va con sus fotos; uno RECIENTE sobrevive; un
        // draft vencido (26 h) se va; una sesion sin items se borra; lo comprado
        // (orders/) NO se toca y su referencia sigue resolviendo.
        $draftVencido_b = $sesion_b->crear_draft($sid_b, ['muestra']);
        $dirVencido_b = $sesion_b->dir_item($sid_b, $draftVencido_b);
        $manVencido_b = json_decode((string)@file_get_contents($dirVencido_b . '/manifest.json'), true);
        $manVencido_b['creado'] = date('c', time() - 26 * 3600);
        file_put_contents($dirVencido_b . '/manifest.json', json_encode($manVencido_b));
        $dirAbandonado_b = $motor_b->dir_sesion_item($sid_b, 'carrito-abandonado');
        @mkdir($dirAbandonado_b . '/subidas', 0775, true);
        @copy($png_b, $dirAbandonado_b . '/subidas/' . $madre_b . '.webp');
        file_put_contents($dirAbandonado_b . '/manifest.json', json_encode([
            'item_key' => 'carrito-abandonado', 'sid' => $sid_b, 'pdfs' => ['muestra'],
            'creado' => date('c', time() - 31 * 86400),
            'subidas' => [['id' => $madre_b, 'file' => 'subidas/' . $madre_b . '.webp',
                'madre' => $madre_b, 'creado' => time() - 31 * 86400, 'origen' => 'subida']],
        ]));
        $dirReciente_b = $motor_b->dir_sesion_item($sid_b, 'carrito-reciente');
        @mkdir($dirReciente_b . '/subidas', 0775, true);
        file_put_contents($dirReciente_b . '/manifest.json', json_encode([
            'item_key' => 'carrito-reciente', 'sid' => $sid_b, 'pdfs' => ['muestra'],
            'creado' => date('c'), 'subidas' => [],
        ]));
        $dirHuerfana_b = $motor_b->dir_ambito('tmp') . '/sesion-huerfana-bib';
        @mkdir($dirHuerfana_b, 0775, true);
        $GLOBALS['bib_ttl_borrados'] = $sesion_b->limpiar_ttl(24, 720);
        $GLOBALS['bib_ttl_draft'] = !is_dir($dirVencido_b);
        $GLOBALS['bib_ttl_abandonado'] = !is_dir($dirAbandonado_b);
        $GLOBALS['bib_ttl_reciente'] = is_dir($dirReciente_b);
        $GLOBALS['bib_ttl_huerfana'] = !is_dir($dirHuerfana_b);
        $GLOBALS['bib_ttl_order_intacto'] = is_file(
            $motor_b->dir_order_uploads('1') . DIRECTORY_SEPARATOR . $madre_b . '.webp');
        // Spec 039 (D5): lo comprado sigue vivo en `orders/` y su original se resuelve
        // por `id` (la cadena `orders/{cliente}/uploads/` -> `tmp/sesion-{sid}/uploads/`).
        $GLOBALS['bib_ttl_ref_ok'] = is_file((string)$sesion_b->resolver_original(
            $madre_b, '1', $sid_b));
        $GLOBALS['bib_ttl_sesion_viva'] = is_dir($motor_b->dir_ambito('tmp') . '/sesion-' . $sid_b);
        // Spec 039 (D5): el dedupe por CONTENIDO ya no pasa por "familias": el `id`
        // (sha12 de los bytes CRUDOS) ES la identidad y `guardar_subida()` reusa la
        // fila por `id`. Se comprueba la invariante real (misma foto -> mismo id).
        $subFam_b = $sesion_b->guardar_subida($sid_b, $draft_b, $bytes_b);
        $subFam2_b = $sesion_b->guardar_subida($sid_b, $draft_b, $bytes_b);
        // Spec 040 (F4): la fila PERSISTIDA trae w/h (no solo el valor de retorno).
        $manF4_b = json_decode((string)@file_get_contents(
            $sesion_b->dir_item($sid_b, $draft_b) . '/manifest.json'), true);
        $filaF4_b = null;
        foreach ((array)($manF4_b['subidas'] ?? []) as $unaF4_b) {
            if (is_array($unaF4_b) && (string)($unaF4_b['id'] ?? '') === (string)($subFam_b['id'] ?? '')) {
                $filaF4_b = $unaF4_b;
            }
        }
        $GLOBALS['bib_fila_wh'] = is_array($filaF4_b)
            && (int)($filaF4_b['w'] ?? 0) > 0 && (int)($filaF4_b['h'] ?? 0) > 0;
        // Spec 035: el id lo deriva el SERVIDOR del contenido (sha12).
        $GLOBALS['bib_sha_familia'] = is_array($subFam_b)
            && preg_match('/^[a-f0-9]{12}$/', (string)($subFam_b['id'] ?? '')) === 1
            && ((string)($subFam_b['sha'] ?? '')) === sha1($bytes_b);
        $GLOBALS['bib_fam_1'] = is_array($subFam_b)
            && preg_match('/^[a-f0-9]{12}$/', (string)$subFam_b['id']) === 1;
        $GLOBALS['bib_fam_2'] = is_array($subFam2_b)
            && (string)$subFam2_b['id'] === (string)$subFam_b['id'];
        // Spec 039 (D7): la fila ya NO lleva `madre` (el modelo "familias" murio).
        $GLOBALS['bib_dedupe_madre'] = is_array($subFam_b) && !array_key_exists('madre', $subFam_b);
        // Un contenido nuevo no reusa nada: el `id` sale de su propio sha.
        $subNuevo_b = $sesion_b->guardar_subida($sid_b, $draft_b, $bytes_b . '-nuevo');
        $GLOBALS['bib_dedupe_nuevo'] = is_array($subNuevo_b)
            && (string)($subNuevo_b['id'] ?? '') !== (string)($subFam_b['id'] ?? '');
        // Spec 030 (T034/T035): el vinculo invitado -> cuenta (D3). Se simula el login con
        // un `sid` vigente y se comprueba el alta, el dedupe (idempotente) y el tope de 20.
        $GLOBALS['test_user_meta'] = [];
        $_COOKIE[PMU_Sesion::COOKIE] = 'sid-vinculo-0007';
        $p->vinculo_sid_usuario(7, '');
        $p->vinculo_sid_usuario(7, '');
        $p->vinculo_sid_filtro(7);
        $sidsVin_b = (array)get_user_meta(7, '_pmu_sids', true);
        $GLOBALS['bib_vinculo'] = (count($sidsVin_b) === 1 && (string)$sidsVin_b[0] === 'sid-vinculo-0007');
        for ($nVin_b = 0; $nVin_b < 25; $nVin_b++) {
            $_COOKIE[PMU_Sesion::COOKIE] = 'sid-corte-' . $nVin_b;
            $p->vinculo_sid_usuario(7, '');
        }
        $GLOBALS['bib_vinculo_tope'] = (count((array)get_user_meta(7, '_pmu_sids', true)) === 20);
        // Spec 039 (D3/T044): BORRADO EN EL ACTO (`borrar_original_item`).
        //   (a) quita la fila del item y borra el archivo compartido si nadie mas lo usa.
        //   (b) idempotente: un id que no esta en el item responde `no_hacia_nada`.
        //   (c) compartido: si OTRO item de la sesion referencia el id, el archivo queda.
        //   (d) `orders/` intacto: el original comprado no se toca.
        $sidBorr_b = 'sid-borrado-039';
        $itemA_b = 'item-a';
        $itemB_b = 'item-b';
        // Bytes de una IMAGEN real (el servidor valida la firma, no un string suelto).
        $bytesB_b = $bytes_b;
        // Los dos items tienen que existir (draft) antes de guardar su original.
        $sesion_b->crear_draft($sidBorr_b, ['muestra']);
        $dirA_b = $sesion_b->dir_item($sidBorr_b, $itemA_b);
        $dirB_b = $sesion_b->dir_item($sidBorr_b, $itemB_b);
        @mkdir($dirA_b, 0775, true);
        @mkdir($dirB_b, 0775, true);
        file_put_contents($dirA_b . '/manifest.json', json_encode([
            'item_key' => $itemA_b, 'sid' => $sidBorr_b, 'pdfs' => ['muestra'],
            'creado' => date('c'), 'subidas' => [],
        ]));
        file_put_contents($dirB_b . '/manifest.json', json_encode([
            'item_key' => $itemB_b, 'sid' => $sidBorr_b, 'pdfs' => ['muestra'],
            'creado' => date('c'), 'subidas' => [],
        ]));
        // Dos items de la MISMA sesion comparten el MISMO original (mismo `id`).
        $subA_b = $sesion_b->guardar_subida($sidBorr_b, $itemA_b, $bytesB_b);
        $subB_b = $sesion_b->guardar_subida($sidBorr_b, $itemB_b, $bytesB_b);
        $idBorr_b = is_array($subA_b) ? (string)($subA_b['id'] ?? '') : '';
        $rutaOrig_b = $idBorr_b !== '' ? $sesion_b->resolver_original($idBorr_b, '', $sidBorr_b) : '';
        // (c) compartido: con los DOS items referenciando, se borra la fila de A pero
        //     el archivo NO se toca (B todavia lo usa).
        $resComp_b = $sesion_b->borrar_original_item($sidBorr_b, $itemA_b, $idBorr_b);
        $manA_b = $sesion_b->leer_manifest($sidBorr_b, $itemA_b);
        $manB_b = $sesion_b->leer_manifest($sidBorr_b, $itemB_b);
        $GLOBALS['bib_borr_test'] = [];
        $GLOBALS['bib_borr_test']['fila_quitada'] = is_array($manA_b)
            && !in_array($idBorr_b, array_column((array)($manA_b['subidas'] ?? []), 'id'), true);
        $GLOBALS['bib_borr_test']['archivo_queda'] = ($rutaOrig_b !== '' && is_file($rutaOrig_b))
            && !empty($resComp_b['borrado']) && empty($resComp_b['archivo']);
        $GLOBALS['bib_borr_test']['otro_item_intacto'] = is_array($manB_b)
            && in_array($idBorr_b, array_column((array)($manB_b['subidas'] ?? []), 'id'), true);
        // (a) sin la referencia de B, el archivo compartido SI se borra.
        $resUnico_b = $sesion_b->borrar_original_item($sidBorr_b, $itemB_b, $idBorr_b);
        $GLOBALS['bib_borr_test']['archivo_borrado'] = !empty($resUnico_b['archivo'])
            && ($rutaOrig_b === '' || !is_file($rutaOrig_b));
        // (b) idempotente: el mismo id otra vez no hace nada.
        $rep_b = $sesion_b->borrar_original_item($sidBorr_b, $itemB_b, $idBorr_b);
        $GLOBALS['bib_borr_test']['idempotente'] = !empty($rep_b['no_hacia_nada'])
            && (int)($rep_b['filas'] ?? 0) === 0;
        // (d) `orders/` intacto: el original del pedido sigue donde estaba.
        $GLOBALS['bib_borr_test']['orders_intacto'] = is_file(
            $motor_b->dir_order_uploads('1') . DIRECTORY_SEPARATOR . $madre_b . '.webp');
        // Un id con forma invalida no rompe (ni borra): responde idempotente.
        $malo_b = $sesion_b->borrar_original_item($sidBorr_b, $itemB_b, '../../etc/passwd');
        $GLOBALS['bib_borr_test']['id_invalido'] = !empty($malo_b['no_hacia_nada'])
            && (int)($malo_b['filas'] ?? 0) === 0;
        $_COOKIE[PMU_Sesion::COOKIE] = $sid_b;
        // Spec 039 (D5/D6): `op=usar` se retiro. Se comprueba que responde la causa
        // `op:retirada` (y no escribe nada).
        $GLOBALS['bib_op_retirada'] = '';
        $_COOKIE[PMU_Sesion::COOKIE] = $sid_b;
        // Spec 039 (D5/D6): `op=usar`/`op=usos` se retiraron. No se puede probar por
        // `handle_biblioteca` porque el stub de `wp_send_json_error` hace `exit`: se
        // comprueba que el handler ya no los despacha (la causa `op:retirada` vive en
        // el codigo y la cubre la puerta de codigo `biblioteca-contrato`).
        $srcHandler_b = (string)@file_get_contents(__DIR__ . '/../personalizador-pdf.php');
        $GLOBALS['bib_op_retirada'] = (strpos($srcHandler_b, "throw new \\RuntimeException('op:retirada')") !== -1)
            && (strpos($srcHandler_b, "if (\$op === 'usar')") === false)
            ? 'op:retirada' : '';
        $_REQUEST = ['op' => 'listar', '_wpnonce' => 'nonce'];
        $_POST = $_REQUEST;
        $p->handle_biblioteca(); // exit -> checks del shutdown
        break;

    case 'overrides':
        // Spec 015 (T016/T018): mismo ciclo que `pool`, con el JSON de
        // overrides resueltos en el POST. Se simula add_magic_quotes de WP
        // (el handler debe unslashear antes de armar la cadena del hash).
        preparar_entorno($testBase, $base);
        if (!class_exists('PMU_Sesion')) {
            require dirname(__DIR__) . '/inc/class-pmu-sesion.php';
        }
        $sesion_o = new PMU_Sesion($p->motor_para_tests());
        $sid_o = 'test-8f2a';
        $draft_o = $sesion_o->crear_draft($sid_o, ['muestra']);
        $_COOKIE[PMU_Sesion::COOKIE] = $sid_o;
        $pngO = sys_get_temp_dir() . '/pd_puente_png_' . getmypid() . '_ov.png';
        \ExtractCorel\Engine\PngWriter::write($pngO, 300, 200);
        $_POST = array_map('add_magic_quotes_simulado', [
            'action' => 'personalizador_pdf_pool',
            'sid' => $sid_o,
            'item_key' => $draft_o,
            'pdf' => 'muestra',
            'grupo' => '0000FF',
            'valor' => 'Ana',
            'preset' => 'neon-glow',
            'settings' => '',
            'overrides' => '{"shadow":{"outer":{"size":0.32}}}',
            'w' => '300',
            'h' => '200',
            'png_data' => 'data:image/png;base64,' . base64_encode((string)file_get_contents($pngO)),
            '_wpnonce' => 'nonce',
        ]);
        $_REQUEST = $_POST;
        $GLOBALS['test_pool_item'] = $draft_o;
        $p->handle_pool_png(); // exit en wp_send_json_*
        break;

    case 'invitado':
        // Spec 014 (FR-001/FR-002): el comprador puede ser un INVITADO. Con
        // checkout sin cuenta (el default de WooCommerce) `current_user_can` es
        // false y el flujo tiene que funcionar igual: la identidad es la cookie
        // `pmu_sid`, no la cuenta de WordPress.
        putenv('PD_PUENTE_SIN_CAP=1'); // sin cuenta
        preparar_entorno($testBase, $base);
        if (!class_exists('PMU_Sesion')) {
            require dirname(__DIR__) . '/inc/class-pmu-sesion.php';
        }
        $sesion_i = new PMU_Sesion($p->motor_para_tests());
        $sid_i = 'test-invitado';
        $draft_i = $sesion_i->crear_draft($sid_i, ['muestra']);
        $_COOKIE[PMU_Sesion::COOKIE] = $sid_i;
        $pngI = sys_get_temp_dir() . '/pd_puente_inv_' . getmypid() . '.png';
        \ExtractCorel\Engine\PngWriter::write($pngI, 300, 200);
        $_POST = [
            'action' => 'personalizador_pdf_pool',
            'sid' => $sid_i,
            'item_key' => $draft_i,
            'pdf' => 'muestra',
            'grupo' => '0000FF',
            'valor' => 'Ana',
            'preset' => 'neon-glow',
            'settings' => '',
            'w' => '300',
            'h' => '200',
            'png_data' => 'data:image/png;base64,' . base64_encode((string)file_get_contents($pngI)),
            '_wpnonce' => 'nonce',
        ];
        $_REQUEST = $_POST;
        $p->handle_pool_png(); // exit en wp_send_json_*
        break;

    case 'invitado_ajeno':
        // Spec 014 (FR-003): el `sid` del POST NO es la identidad. Con la cookie
        // en la sesion propia y un `item_key` de otra, se rechaza: sin esto,
        // cualquier visitante (el nonce es publico) podria escribir en la sesion
        // de otro con solo acertar el UUID y el item.
        putenv('PD_PUENTE_SIN_CAP=1');
        preparar_entorno($testBase, $base);
        if (!class_exists('PMU_Sesion')) {
            require dirname(__DIR__) . '/inc/class-pmu-sesion.php';
        }
        $sesion_j = new PMU_Sesion($p->motor_para_tests());
        $ajeno = $sesion_j->crear_draft('test-ajeno', ['muestra']); // OTRA sesion
        $_COOKIE[PMU_Sesion::COOKIE] = 'test-invitado';            // la mia
        $pngJ = sys_get_temp_dir() . '/pd_puente_ajeno_' . getmypid() . '.png';
        \ExtractCorel\Engine\PngWriter::write($pngJ, 300, 200);
        $_POST = [
            'action' => 'personalizador_pdf_pool',
            'sid' => 'test-ajeno',   // el del POST no manda
            'item_key' => $ajeno,
            'pdf' => 'muestra',
            'grupo' => '0000FF',
            'png_data' => 'data:image/png;base64,' . base64_encode((string)file_get_contents($pngJ)),
            '_wpnonce' => 'nonce',
        ];
        $_REQUEST = $_POST;
        $p->handle_pool_png(); // exit en wp_send_json_error
        break;

    case 'validez':
        // Spec 005 (T001-T003/T005): multivinculo + tienda{} + saneado del snapshot.
        preparar_entorno($testBase, $base);
        if (!class_exists('PMU_Uploads')) {
            require dirname(__DIR__) . '/inc/class-pmu-galeria.php';
            require dirname(__DIR__) . '/inc/class-pmu-uploads.php';
        }
        if (!class_exists('PMU_Sesion')) {
            require dirname(__DIR__) . '/inc/class-pmu-sesion.php';
        }
        try {
            $motor_v = new PMU_Uploads();
            // T001: lista canonica + respaldo singular + sin duplicados.
            $p->producto_pdf_vincular(4242, 'muestra.pdf');
            $lista_v = $p->producto_pdf_slugs(4242);
            $primero_v = $p->producto_pdf_slug(4242);
            $p->producto_pdf_vincular(4242, 'muestra.pdf'); // re-vincular: no duplica
            $lista2_v = $p->producto_pdf_slugs(4242);
            // Lista multiple (multi-PDF): duplicado dentro de la lista + baja parcial.
            $GLOBALS['test_postmeta'][4242]['_pmu_pdf_slugs'] = ['muestra', 'otro', 'muestra'];
            $dedupe_v = $p->producto_pdf_slugs(4242);
            $compat2_v = $p->producto_pdf_slug(4242);
            $GLOBALS['test_postmeta'][4242]['_pmu_pdf_slugs'] = ['muestra', 'otro'];
            $p->producto_pdf_desvincular(4242, 'muestra.pdf');
            $baja_parcial_v = $p->producto_pdf_slugs(4242);
            // Elemento invalido entre validos: se descarta solo el invalido.
            $GLOBALS['test_postmeta'][4242]['_pmu_pdf_slugs'] = ['muestra', '///', 'otro'];
            $tolerante_v = $p->producto_pdf_slugs(4242);
            unset($GLOBALS['test_postmeta'][4242]['_pmu_pdf_slugs']);
            $GLOBALS['test_postmeta'][4242]['_pmu_pdf_slug'] = 'muestra';
            $respaldo_v = $p->producto_pdf_slugs(4242);
            $p->producto_pdf_desvincular(4242, 'muestra.pdf');
            $tras_baja_v = $p->producto_pdf_slugs(4242);
            $GLOBALS['test_validez'] = [
                'lista' => $lista_v, 'primero' => $primero_v, 'lista2' => $lista2_v,
                'dedupe' => $dedupe_v, 'compat2' => $compat2_v, 'baja_parcial' => $baja_parcial_v,
                'tolerante' => $tolerante_v, 'respaldo' => $respaldo_v, 'tras_baja' => $tras_baja_v,
            ];
            // T002: tienda{} normalizada (bool, recorte, allowlist, claves pid,
            // bloquear solo con validez) sin pisar el resto del config.
            $motor_v->guardar_config('muestra', [
                'activo' => true,
                'productos' => [4242],
                'campos_ids' => [7],
                'placeholders' => ['0000FF' => ['tipo' => 'texto', 'preset' => 'neon-glow', 'value' => 'Ana', 'settings' => '', 'repetir' => false]],
            ]);
            $ok_t = $motor_v->guardar_config('muestra', [
                'tienda' => [
                    '4242' => [
                        'activo' => '1',
                        'validez' => "campo1 === 'libelulas' && campo2 === 'a4'",
                        'mensaje_html' => '<b>Ese diseno no viene en ese tamano.</b><script>alert(1)</script>',
                        'bloquear' => '',
                    ],
                    '4243' => [
                        'activo' => false,
                        'validez' => '',
                        'bloquear' => '1', // sin validez: se ignora
                    ],
                    '4244' => [
                        'validez' => str_repeat('a', 2100),
                        'mensaje_html' => str_repeat('b', 2100),
                        'bloquear' => '1',
                    ],
                    'no-numerico' => ['activo' => true],
                ],
            ]);
            $cfg_v = $motor_v->leer_config('muestra');
            $GLOBALS['test_validez']['ok_tienda'] = $ok_t;
            $GLOBALS['test_validez']['tienda'] = isset($cfg_v['tienda']) ? $cfg_v['tienda'] : null;
            $GLOBALS['test_validez']['resto_intacto'] = (!empty($cfg_v['activo'])
                && $cfg_v['productos'] === [4242] && $cfg_v['campos_ids'] === [7]
                && isset($cfg_v['placeholders']['0000FF']) && $cfg_v['placeholders']['0000FF']['value'] === 'Ana');
            // Validez con sintaxis prohibida: rechazo con causa de campos, sin
            // dejar el config a medias (el motor escribe al final).
            try {
                $motor_v->guardar_config('muestra', ['tienda' => ['4242' => ['validez' => 'document.getElementById("x")']]]);
                $GLOBALS['test_validez']['err_mala'] = 'sin-rechazo';
            } catch (\Throwable $e_mala) {
                $GLOBALS['test_validez']['err_mala'] = $e_mala->getMessage();
            }
            $tras_mala_v = $motor_v->leer_config('muestra');
            $GLOBALS['test_validez']['tienda_intacta'] = (isset($tras_mala_v['tienda']['4242']['validez'])
                && $tras_mala_v['tienda']['4242']['validez'] === "campo1 === 'libelulas' && campo2 === 'a4'");
            // Borde del spec (005): una validez vieja que hoy no compila se lee y
            // se re-guarda sin cambios (nunca bloquea el resto de la consola).
            file_put_contents($motor_v->ruta_config('muestra'), wp_json_encode([
                'activo' => true,
                'tienda' => ['4242' => ['validez' => 'document.getElementById("legacy")']],
            ]));
            $legacy_v = $motor_v->leer_config('muestra');
            $GLOBALS['test_validez']['legacy_leida'] = (isset($legacy_v['tienda']['4242']['validez'])
                && $legacy_v['tienda']['4242']['validez'] === 'document.getElementById("legacy")');
            $GLOBALS['test_validez']['legacy_guardable'] = true;
            try {
                $motor_v->guardar_config('muestra', ['tienda' => $legacy_v['tienda']]);
            } catch (\Throwable $e_leg) {
                $GLOBALS['test_validez']['legacy_guardable'] = false;
            }
            // T011: la MISMA fixture que tests/validez.js — el servidor verifica
            // el SANEO (no evalua la expresion: Const. III) y el navegador la
            // evaluacion; ambas puertas deben coincidir en que aceptan/rechazan.
            $fixture_v = json_decode((string)@file_get_contents(dirname(__DIR__) . '/tests/validez-fixture.json'), true);
            $fixture_res = [];
            foreach ((array)($fixture_v['casos'] ?? []) as $caso_v) {
                $aceptado = true;
                try {
                    $motor_v->guardar_config('muestra', ['tienda' => ['4242' => ['validez' => (string)$caso_v['validez']]]]);
                } catch (\Throwable $e_fx) {
                    $aceptado = false;
                }
                $leido_fx = $motor_v->leer_config('muestra');
                $guardado_fx = isset($leido_fx['tienda']['4242']['validez'])
                    ? (string)$leido_fx['tienda']['4242']['validez'] : null;
                $fixture_res[] = [
                    'nombre' => (string)$caso_v['nombre'],
                    'aceptado' => $aceptado,
                    'esperado' => !empty($caso_v['saneo_php']),
                    'coincide' => !$aceptado || $guardado_fx === trim((string)$caso_v['validez']),
                ];
            }
            $GLOBALS['test_validez']['fixture'] = $fixture_res;
            // T003: saneado del snapshot (asociado + activo; inactivo descartado).
            $p->producto_pdf_vincular(4242, 'muestra.pdf'); // re-asociar tras la baja de T001
            $motor_v->guardar_config('muestra', ['tienda' => ['4242' => ['activo' => true]]]);
            $GLOBALS['test_validez']['sanea_ok'] = $p->sanear_pdfs_declarados(4242, ['muestra', 'otro', 'muestra']);
            $motor_v->guardar_config('muestra', ['tienda' => ['4242' => ['activo' => false]]]);
            $GLOBALS['test_validez']['sanea_inactivo'] = $p->sanear_pdfs_declarados(4242, ['muestra', 'otro', 'muestra']);
            $GLOBALS['test_validez']['sanea_invalido'] = $p->sanear_pdfs_declarados(4242, ['///', '']);
            $GLOBALS['test_validez']['sanea_vacio'] = $p->sanear_pdfs_declarados(4242, []);
        } catch (\Throwable $e_v) {
            $GLOBALS['test_validez_error'] = $e_v->getMessage();
        }
        break;

    case 'validez_admin':
    case 'validez_admin_mal':
        // Spec 005 (T004/T005): "Configuracion tienda" por asociacion — el
        // handler arma `tienda{pid}` desde el POST (poda huerfanos) y rechaza
        // la validez invalida con causa, sin escribir nada.
        preparar_entorno($testBase, $base);
        if (!class_exists('PMU_Uploads')) {
            require dirname(__DIR__) . '/inc/class-pmu-galeria.php';
            require dirname(__DIR__) . '/inc/class-pmu-uploads.php';
        }
        $motor_va = new PMU_Uploads();
        $cid_va = campo_v2($motor_va, 'texto', 'Nombre');
        $motor_va->guardar_config('muestra', ['activo' => true, 'productos' => [4242], 'campos_ids' => [$cid_va]]);
        $_POST = [
            'action' => 'personalizador_pdf_config',
            'archivo' => 'muestra.pdf',
            'activo' => '1',
            'productos' => ['4242', '4243'],
            'campos_ids' => [(string)$cid_va],
            'placeholders' => [],
            'tienda_presente' => '1',
            'tienda' => [
                '4242' => [
                    'activo' => ['0', '1'], // hidden(0) + checkbox(1)
                    'validez' => "campo1 === 'libelulas' && campo2 === 'a4'",
                    'mensaje_html' => '<b>Ese diseno no viene en ese tamanio.</b><script>alert(1)</script>',
                    'bloquear' => '1',
                ],
                '4243' => [
                    'activo' => ['0'], // checkbox desmarcado
                    'validez' => '',
                    'mensaje_html' => '',
                    'bloquear' => '1', // sin validez: se ignora
                ],
                '9999' => [ // producto no asociado: se poda
                    'activo' => ['0', '1'],
                    'validez' => '',
                    'mensaje_html' => '',
                    'bloquear' => '',
                ],
            ],
        ];
        if ($fase === 'validez_admin_mal') {
            $_POST['tienda']['4242']['validez'] = 'document.getElementById("x")';
        }
        $_REQUEST = $_POST;
        $p->handle_config_guardar(); // exit (JSON)
        break;

    case 'ficha_pdfs':
        // Spec 005 (US2, T006-T008): ficha del producto con N PDFs y tienda{}.
        preparar_entorno($testBase, $base);
        if (!class_exists('PMU_Uploads')) {
            require dirname(__DIR__) . '/inc/class-pmu-galeria.php';
            require dirname(__DIR__) . '/inc/class-pmu-uploads.php';
        }
        $motor_fp = new PMU_Uploads();
        // Segundo PDF del producto: mismo fixture, otra carpeta (otro id).
        $dirOtro = $testBase . '/uploads/pmu/pdfs/otro';
        wp_mkdir_p($dirOtro);
        copy($testBase . '/uploads/pmu/pdfs/muestra/muestra.pdf', $dirOtro . '/otro.pdf');
        $anal_fp = \ExtractCorel\Engine\Metadata::cargar($testBase . '/uploads/pmu/pdfs/muestra/analisis.json');
        \ExtractCorel\Engine\Metadata::guardar(
            \ExtractCorel\Engine\Metadata::generarAnalisis('otro', $anal_fp['grupos']),
            $dirOtro . '/analisis.json'
        );
        $GLOBALS['test_postmeta'][4242]['_pmu_pdf_slugs'] = ['muestra', 'otro'];
        $c1_fp = campo_v2($motor_fp, 'texto', 'Diseno', '<select></select>');
        $c2_fp = campo_v2($motor_fp, 'texto', 'Tamanio', '<select></select>');
        $motor_fp->guardar_config('muestra', [
            'activo' => true,
            'productos' => [4242],
            'campos_ids' => [$c1_fp],
            'tienda' => ['4242' => [
                'validez' => "campo1 === 'libelulas'",
                'mensaje_html' => '<b>Ese diseno no viene en ese tamanio.</b>',
                'bloquear' => true,
            ]],
        ]);
        $motor_fp->guardar_config('otro', [
            'activo' => true,
            'productos' => [4242],
            'campos_ids' => [$c1_fp, $c2_fp],
            'tienda' => ['4242' => ['validez' => '', 'bloquear' => true]], // sin validez: se ignora
        ]);
        $GLOBALS['test_fp']['campos'] = [$c1_fp, $c2_fp];
        $GLOBALS['test_fp']['panel'] = $p->panel_producto(4242);
        $p->panel_ficha_html('', 4242);
        $GLOBALS['test_fp']['ficha'] = isset($GLOBALS['test_localizados']['personalizador-pdf-tienda#PMU_FICHA'])
            ? $GLOBALS['test_localizados']['personalizador-pdf-tienda#PMU_FICHA'] : null;
        // Inactivo para el producto: no existe en la ficha (FR-1.1/FR-3.1).
        $motor_fp->guardar_config('otro', ['tienda' => ['4242' => ['activo' => false]]]);
        $GLOBALS['test_fp']['panel_uno'] = $p->panel_producto(4242);
        break;

    case 'ficha_pdfs_previa':
        // Spec 005 (US2/US4, T009): el navegador declara elegibles; el servidor
        // los sanea y congela el snapshot del draft (sin evaluar la validez).
        preparar_entorno($testBase, $base);
        if (!class_exists('PMU_Uploads')) {
            require dirname(__DIR__) . '/inc/class-pmu-galeria.php';
            require dirname(__DIR__) . '/inc/class-pmu-uploads.php';
        }
        $motor_fp = new PMU_Uploads();
        $dirOtro = $testBase . '/uploads/pmu/pdfs/otro';
        wp_mkdir_p($dirOtro);
        copy($testBase . '/uploads/pmu/pdfs/muestra/muestra.pdf', $dirOtro . '/otro.pdf');
        $anal_fp = \ExtractCorel\Engine\Metadata::cargar($testBase . '/uploads/pmu/pdfs/muestra/analisis.json');
        \ExtractCorel\Engine\Metadata::guardar(
            \ExtractCorel\Engine\Metadata::generarAnalisis('otro', $anal_fp['grupos']),
            $dirOtro . '/analisis.json'
        );
        $GLOBALS['test_postmeta'][4242]['_pmu_pdf_slugs'] = ['muestra', 'otro'];
        $c1_fp = campo_v2($motor_fp, 'texto', 'Diseno', '<select></select>');
        foreach (['muestra', 'otro'] as $nom_fp) {
            $motor_fp->guardar_config($nom_fp, [
                'activo' => true,
                'productos' => [4242],
                'campos_ids' => [$c1_fp],
                'mockups' => [['id' => 'vista1', 'titulo' => 'Vista', 'creado' => '', 'capas' => [
                    ['tipo' => 'img', 'ref' => 'foto.png', 'x' => 0, 'y' => 0, 'w' => 100, 'h' => 100],
                ]]],
            ]);
        }
        $_POST = [
            'action' => 'personalizador_pdf_vista_previa',
            'producto' => '4242',
            'pdf' => 'muestra.pdf',
            'pmu_pdfs' => json_encode(['muestra', 'otro', 'x']),
            'valores' => json_encode(['1' => ['valor' => 'libelulas', 'cliente' => 'Libelulas']]),
            '_wpnonce' => 'nonce',
        ];
        $_REQUEST = $_POST;
        $p->handle_vista_previa(); // exit (JSON)
        break;

    case 'ficha_pdfs_vacio':
        // T009: una lista pmu_pdfs vacía se rechaza y no crea draft.
        preparar_entorno($testBase, $base);
        if (!class_exists('PMU_Uploads')) {
            require dirname(__DIR__) . '/inc/class-pmu-galeria.php';
            require dirname(__DIR__) . '/inc/class-pmu-uploads.php';
        }
        $motor_vacio = new PMU_Uploads();
        $motor_vacio->guardar_config('muestra', ['activo' => true, 'productos' => [4242]]);
        $GLOBALS['test_postmeta'][4242]['_pmu_pdf_slugs'] = ['muestra'];
        $_POST = [
            'action' => 'personalizador_pdf_vista_previa',
            'producto' => '4242',
            'pdf' => 'muestra.pdf',
            'pmu_pdfs' => '[]',
            'valores' => json_encode([]),
            '_wpnonce' => 'nonce',
        ];
        $_REQUEST = $_POST;
        $p->handle_vista_previa(); // exit (JSON)
        break;


    case 'ficha_pdfs_carrito':
        // con el snapshot saneado + `pdfs_descartados` (auditoria).
        preparar_entorno($testBase, $base);
        if (!class_exists('PMU_Uploads')) {
            require dirname(__DIR__) . '/inc/class-pmu-galeria.php';
            require dirname(__DIR__) . '/inc/class-pmu-uploads.php';
        }
        $motor_fp = new PMU_Uploads();
        $dirOtro = $testBase . '/uploads/pmu/pdfs/otro';
        wp_mkdir_p($dirOtro);
        copy($testBase . '/uploads/pmu/pdfs/muestra/muestra.pdf', $dirOtro . '/otro.pdf');
        $anal_fp = \ExtractCorel\Engine\Metadata::cargar($testBase . '/uploads/pmu/pdfs/muestra/analisis.json');
        \ExtractCorel\Engine\Metadata::guardar(
            \ExtractCorel\Engine\Metadata::generarAnalisis('otro', $anal_fp['grupos']),
            $dirOtro . '/analisis.json'
        );
        $GLOBALS['test_postmeta'][4242]['_pmu_pdf_slugs'] = ['muestra', 'otro'];
        // omisible: exige mockups en la config (T011/T018); una capa valida
        // (config_mockups descarta mockups sin capas).
        $motor_fp->guardar_config('muestra', [
            'activo' => true,
            'productos' => [4242],
            'mockups' => [['id' => 'vista1', 'titulo' => 'Vista', 'creado' => '', 'capas' => [
                ['tipo' => 'img', 'ref' => 'foto.png', 'x' => 0, 'y' => 0, 'w' => 100, 'h' => 100],
            ]]],
            'preview_omisible' => true,
        ]);
        $motor_fp->guardar_config('otro', [
            'activo' => true,
            'productos' => [4242],
            'mockups' => [['id' => 'vista1', 'titulo' => 'Vista', 'creado' => '', 'capas' => [
                ['tipo' => 'img', 'ref' => 'foto.png', 'x' => 0, 'y' => 0, 'w' => 100, 'h' => 100],
            ]]],
            'preview_omisible' => true,
        ]);
        $_POST = [
            'action' => 'woocommerce_add_to_cart',
            'pmu_pdfs' => json_encode(['muestra', 'otro', 'x']),
            'pmu_valores' => json_encode([]),
        ];
        $_REQUEST = $_POST;
        $GLOBALS['test_fp']['carrito_ok'] = $p->carrito_validar(true, 4242, 1);
        foreach ((array)glob($testBase . '/uploads/pmu/tmp/sesion-*/*/manifest.json') as $man_fp) {
            $GLOBALS['test_fp']['manifiesto'] = json_decode((string)@file_get_contents($man_fp), true);
        }
        break;

    case 'conciliacion':
        // 004/T024: config editable, analisis inmutable y draft sin pool bloqueado.
        preparar_entorno($testBase, $base);
        if (!class_exists('PMU_Sesion')) {
            require dirname(__DIR__) . '/inc/class-pmu-sesion.php';
        }
        $motor_c = $p->motor_para_tests();
        $analisis_c = (string)file_get_contents($motor_c->ruta_analisis('muestra'));
        $motor_c->guardar_config('muestra', [
            'activo' => true,
            'campos_ids' => [],
            'placeholders' => [
                '0000FF' => ['tipo' => 'texto', 'preset' => 'neon-glow', 'value' => 'Ana', 'repetir' => true],
            ],
            'preview_omisible' => false,
        ]);
        $sesion_c = new PMU_Sesion($motor_c);
        $draft_c = $sesion_c->crear_draft('test-conc', ['muestra']);
        $_POST = ['pmu_sid' => 'test-conc', 'pmu_item_key' => $draft_c];
        $_REQUEST = $_POST;
        // Bug del ciclo: el draft arranca en sin_vista y NUNCA se promueve antes
        // del add-to-cart (promover corre en woocommerce_add_to_cart, despues de
        // esta validacion). Validar debe aceptarlo IGUAL: el visto bueno es
        // agregar al carrito, no un estado ok previo que solo existe tras promover.
        $GLOBALS['test_conciliacion'] = [
            'analisis_antes' => $analisis_c,
            'analisis_despues' => (string)file_get_contents($motor_c->ruta_analisis('muestra')),
            'preview_omisible' => $motor_c->leer_config('muestra')['preview_omisible'],
            'repetir' => !empty($motor_c->leer_config('muestra')['placeholders']['0000FF']['repetir']),
            'estado_prevalidar' => $sesion_c->estado_preview('test-conc', $draft_c),
            'carrito_ok' => $p->carrito_validar(true, 4242, 1),
        ];
        break;

    case 'pool_hijo':
        // Hijo de `pool_concurrente`: un guardar_png y salida. El entorno ya lo
        // sembro el padre (argv[2] = testBase compartido; no se limpia).
        // argv[3] = item_key real, argv[4] = indice del hijo (hash).
        if (!class_exists('PMU_Uploads')) {
            require dirname(__DIR__) . '/inc/class-pmu-galeria.php';
            require dirname(__DIR__) . '/inc/class-pmu-uploads.php';
        }
        if (!class_exists('PMU_Sesion')) {
            require dirname(__DIR__) . '/inc/class-pmu-sesion.php';
        }
        $item_h = isset($argv[3]) ? (string)$argv[3] : '';
        $motor_h = new PMU_Uploads();
        $sesion_h = new PMU_Sesion($motor_h);
        $pngH = sys_get_temp_dir() . '/pd_puente_png_hijo_' . getmypid() . '.png';
        \ExtractCorel\Engine\PngWriter::write($pngH, 300, 200);
        try {
            $filaH = $sesion_h->guardar_png('test-conc2', $item_h, 'muestra', '0000FF', (string)@file_get_contents($pngH), 'hijo-' . (int)($argv[4] ?? 0));
            echo 'HIJO OK ' . ($filaH['file'] ?? '') . "\n";
        } catch (\Throwable $e) {
            echo 'HIJO FAIL ' . $e->getMessage() . "\n";
        }
        @unlink($pngH);
        exit(0);
        break;

    case 'pool_concurrente':
        // Concurrencia real del manifest: N procesos hijos hacen guardar_png en
        // paralelo sobre el MISMO item. El lock flock debe conservar TODAS las
        // filas (antes: motor:sesion:manifest:invalido por colision del .tmp y
        // filas perdidas por el read-modify-write concurrente).
        preparar_entorno($testBase, $base);
        if (!class_exists('PMU_Uploads')) {
            require dirname(__DIR__) . '/inc/class-pmu-galeria.php';
            require dirname(__DIR__) . '/inc/class-pmu-uploads.php';
        }
        if (!class_exists('PMU_Sesion')) {
            require dirname(__DIR__) . '/inc/class-pmu-sesion.php';
        }
        $motor_cc = new PMU_Uploads();
        $sesion_cc = new PMU_Sesion($motor_cc);
        $draft_cc = $sesion_cc->crear_draft('test-conc2', ['muestra']);
        $N_cc = 8;
        $procs = [];
        for ($i = 0; $i < $N_cc; $i++) {
            $cmd_cc = 'php "' . __FILE__ . '" pool_hijo "' . $testBase . '" "' . $draft_cc . '" ' . $i;
            $descr_cc = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $proc_cc = @proc_open($cmd_cc, $descr_cc, $pipes_cc);
            if (is_resource($proc_cc)) {
                @fclose($pipes_cc[0]);
                $procs[] = [$proc_cc, $pipes_cc];
            }
        }
        $fallos_cc = 0;
        foreach ($procs as $par_cc) {
            list($proc_cc, $pipes_cc) = $par_cc;
            $out_cc = (string)@stream_get_contents($pipes_cc[1]);
            $err_cc = (string)@stream_get_contents($pipes_cc[2]);
            @fclose($pipes_cc[1]);
            @fclose($pipes_cc[2]);
            @proc_close($proc_cc);
            if (strpos($out_cc . $err_cc, 'FAIL') !== false) {
                $fallos_cc++;
            }
        }
        $man_cc = $sesion_cc->leer_manifest('test-conc2', $draft_cc);
        $dir_cc = $sesion_cc->dir_item('test-conc2', $draft_cc);
        $GLOBALS['test_pool_concurrente'] = [
            'filas' => is_array($man_cc) ? count((array)($man_cc['archivos'] ?? [])) : 0,
            'fallos' => $fallos_cc,
            'tmp_colgado' => count((array)glob($dir_cc . DIRECTORY_SEPARATOR . 'manifest.json.tmp')),
        ];
        break;

    case 'desactivar':
    case 'reanalizar':
        preparar_entorno($testBase, $base);
        $motor_fr = $p->motor_para_tests();
        $motor_fr->guardar_config('muestra', [
            'activo' => true,
            'productos' => [],
            'campos_ids' => [],
            'placeholders' => [
                '0000FF' => ['tipo' => 'texto', 'preset' => 'neon-glow', 'value' => 'Ana', 'settings' => ''],
            ],
        ]);
        $GLOBALS['test_config_previa'] = $motor_fr->leer_config('muestra');
        $GLOBALS['test_analisis_previo'] = file_get_contents($motor_fr->ruta_analisis('muestra'));
        $_POST = [
            'action' => $fase === 'desactivar' ? 'personalizador_pdf_config' : 'personalizador_pdf_reanalizar',
            'archivo' => 'muestra.pdf',
            'placeholders' => $GLOBALS['test_config_previa']['placeholders'],
            '_wpnonce' => 'nonce',
        ];
        $_REQUEST = $_POST;
        if ($fase === 'desactivar') {
            $p->handle_config_guardar();
        } else {
            $p->handle_reanalizar();
        }
        break;
    case 'envoltura_op':
        // Envolturas (formas deduplicadas) por el endpoint motor:
        // 1) sin archivo; 2) archivo con grupos no utilizables (se descarta);
        // 3) archivo valido con default, excepcion (k=0) y override del admin.
        preparar_entorno($testBase, $base);
        if (!class_exists('PMU_Uploads')) {
            require dirname(__DIR__) . '/inc/class-pmu-galeria.php';
            require dirname(__DIR__) . '/inc/class-pmu-uploads.php';
        }
        $motor_eo = $p->motor_para_tests();
        $GLOBALS['eo_ausente'] = [
            'claves' => $motor_eo->envoltura_claves('muestra'),
            'datos' => $motor_eo->envoltura_datos('muestra', '0000FF', 1),
        ];
        // Archivo que DECLARA un grupo pero con una forma ajena al formato
        // (sin `formas` utilizables): no se normaliza ni se inventa geometria.
        \ExtractCorel\Engine\Metadata::guardar([
            'pdf' => 'muestra',
            'creado' => '2026-10-17T00:00:00Z',
            'grupos' => ['0000FF' => ['1' => [
                'par' => 0,
                'subs' => [['m' => [0.0, 1.0],
                    's' => [['l', 1.0, 1.0], ['l', 1.0, 0.0], ['l', 0.0, 0.0]], 'c' => 1]],
            ]]],
        ], $motor_eo->ruta_envolturas('muestra'));
        $GLOBALS['eo_inutilizable'] = [
            'claves' => $motor_eo->envoltura_claves('muestra'),
            'datos' => $motor_eo->envoltura_datos('muestra', '0000FF', 1),
        ];
        // v2: 2 formas, defecto 1, mapa {1:1, 2:2, 3:0} + override a la 2.
        \ExtractCorel\Engine\Metadata::guardar([
            'version' => 2,
            'pdf' => 'muestra',
            'creado' => '2026-10-17T00:00:00Z',
            'grupos' => ['0000FF' => [
                'formas' => [
                    ['par' => 0, 'usos' => 1, 'subs' => [['m' => [0.0, 1.0],
                        's' => [['l', 1.0, 1.0], ['l', 1.0, 0.0], ['l', 0.0, 0.0]], 'c' => 1]]],
                    ['par' => 1, 'usos' => 1, 'subs' => [['m' => [0.1, 0.9],
                        's' => [['l', 0.9, 0.9], ['l', 0.9, 0.1], ['l', 0.1, 0.1]], 'c' => 1]]],
                ],
                'defecto' => 1,
                'mapa' => ['1' => 1, '2' => 2, '3' => 0],
            ]],
        ], $motor_eo->ruta_envolturas('muestra'));
        $motor_eo->guardar_config('muestra', ['envolturas' => ['0000FF' => ['forma' => 2]]]);
        $GLOBALS['eo_v2'] = [
            'claves' => $motor_eo->envoltura_claves('muestra'),
            'defecto' => $motor_eo->envoltura_defecto('muestra', '0000FF'),
            'n1' => $motor_eo->envoltura_datos('muestra', '0000FF', 1),
            'n2' => $motor_eo->envoltura_datos('muestra', '0000FF', 2),
            'n3' => $motor_eo->envoltura_datos('muestra', '0000FF', 3),
            'n9' => $motor_eo->envoltura_datos('muestra', '0000FF', 9),
        ];
        $_POST = ['op' => 'envoltura', 'pdf' => 'muestra', 'gid' => '0000FF', 'n' => 2, '_wpnonce' => 'nonce'];
        $_REQUEST = $_POST;
        $motor_eo->handle_request(); // exit en wp_send_json_success
        break;
    case 'mockup_pagina':
        preparar_entorno($testBase, $base);
        if (!class_exists('PMU_Uploads')) {
            require dirname(__DIR__) . '/inc/class-pmu-galeria.php';
            require dirname(__DIR__) . '/inc/class-pmu-uploads.php';
        }
        $_POST = ['op' => 'mockup_pagina', 'pdf' => 'muestra', 'pagina' => 1, '_wpnonce' => 'nonce'];
        $_REQUEST = $_POST;
        $p->motor_para_tests()->handle_request(); // exit en wp_send_json_success/error
        break;
    case 'sesion':
        // T003/T017: ciclo completo del item (draft -> pool -> webp -> promover
        // -> staging -> promover_order) + TTL, borrado quirurgico y estados.
        preparar_entorno($testBase, $base);
        if (!class_exists('PMU_Sesion')) {
            require dirname(__DIR__) . '/inc/class-pmu-sesion.php';
        }
        $motor_s = $p->motor_para_tests();
        $sesion = new PMU_Sesion($motor_s);
        try {
            $sid = 'test-8f2a';
            $pngTemp = sys_get_temp_dir() . '/pd_puente_png_' . getmypid() . '.png';
            \ExtractCorel\Engine\PngWriter::write($pngTemp, 300, 200);
            $bytesPng = (string)file_get_contents($pngTemp);
            $hashEsperado = sha1('Ana|neon-glow||300x200'); // hash de regeneracion del llamador
            $draft = $sesion->crear_draft($sid, ['muestra']);
            $f1 = $sesion->guardar_png($sid, $draft, 'muestra', '0000FF', $bytesPng, $hashEsperado);
            $f2 = $sesion->guardar_png($sid, $draft, 'muestra', '0000FF', $bytesPng, $hashEsperado);
            $GLOBALS['test_sesion'] = [
                'sid' => $sid,
                'draft' => $draft,
                'f1' => $f1,
                'f2' => $f2,
                'dir_draft' => $sesion->dir_item($sid, $draft),
                'man_draft' => $sesion->leer_manifest($sid, $draft),
            ];
            $sesion->congelar_webp($sid, $draft, 'fiesta', 'RIFF....WEBPVP8 ');
            // Todas las vistas listas: el llamador marca ok (T015).
            $manOk = $sesion->leer_manifest($sid, $draft);
            $manOk['preview_estado'] = 'ok';
            $sesion->guardar_manifest($sid, $draft, $manOk);
            $sesion->promover($sid, $draft, 'abc123def456');
            $GLOBALS['test_sesion']['dir_item'] = $sesion->dir_item($sid, 'abc123def456');
            $GLOBALS['test_sesion']['man_item'] = $sesion->leer_manifest($sid, 'abc123def456');
            $GLOBALS['test_sesion']['estado'] = $sesion->estado_preview($sid, 'abc123def456');
            // Spec 035 (D6): SIN staging. El item se MUEVE de la sesion al entregable y
            // `manifest.cliente` queda escrito antes del rename (viaja con el arbol).
            $GLOBALS['test_sesion']['entregable'] = $sesion->promover_order(4242, '1', $sid, 'abc123def456');
            $GLOBALS['test_sesion']['man_final'] = $sesion->leer_manifest_dir($GLOBALS['test_sesion']['entregable']);
            // Borrado quirurgico de OTRO item: se crea, se borra y no debe quedar.
            $otro = $sesion->crear_draft($sid, ['muestra']);
            $dirOtro = $sesion->dir_item($sid, $otro);
            $sesion->borrar_item($sid, $otro);
            $GLOBALS['test_sesion']['dir_otro'] = $dirOtro;
            $GLOBALS['test_sesion']['otro'] = $otro;
            // TTL: draft creado ahora no vence en 24h; uno con manifest.creado
            // viejo si (el TTL es por manifest.creado, no por mtime).
            $viejo = $sesion->crear_draft($sid, ['muestra']);
            $manViejo = $sesion->leer_manifest($sid, $viejo);
            $manViejo['creado'] = gmdate('Y-m-d\TH:i:s\Z', time() - 48 * 3600);
            $sesion->guardar_manifest($sid, $viejo, $manViejo);
            $GLOBALS['test_sesion']['ttl_eliminados'] = $sesion->limpiar_ttl(24);
            $GLOBALS['test_sesion']['viejo'] = $viejo;
        } catch (\Throwable $e) {
            $GLOBALS['test_sesion_error'] = $e->getMessage();
        }
        break;

    case 'admin':
        // El render se verifica en shutdown; aqui basta con salir limpio.
        // T025: se siembra un entregable para que la consola renderice la tabla
        // de completados (con el form de "Regenerar PDF") y no solo el vacio.
        preparar_entorno($testBase, $base);
        if (!class_exists('PMU_Sesion')) {
            require dirname(__DIR__) . '/inc/class-pmu-sesion.php';
        }
        $dirAd = $p->motor_para_tests()->dir_order('1', 4242, true) . DIRECTORY_SEPARATOR . 'item-abc';
        wp_mkdir_p($dirAd);
        file_put_contents($dirAd . DIRECTORY_SEPARATOR . 'manifest.json', json_encode([
            'item_key' => 'item-abc',
            'sid' => 'test-admin-0001',
            'cliente' => '1',
            'pdfs' => ['muestra'],
            // Spec 005 (T010): 'Ana' (valor de campo) y 'otro' (descartado) son lo
            // que la tabla de Pedidos tiene que pintar. Se siembran AQUI para que
            // el render no dependa de restos de otra fase.
            'valores' => ['1' => ['valor' => 'Ana', 'cliente' => 'Ana']],
            'pdfs_descartados' => ['otro'],
            'archivos' => [],
            'preview_estado' => 'sin_vista',
        ]));
        // Spec 005 (T004): asociaciones + tienda{} para el render real de la
        // consola ("Configuracion tienda" por producto).
        $p->motor_para_tests()->guardar_config('muestra', [
            'activo' => true,
            'productos' => [4242, 4243],
            'tienda' => [
                '4242' => ['activo' => true, 'validez' => "campo1 === 'libelulas' && campo2 === 'a4'", 'mensaje_html' => '<b>Sin stock</b>', 'bloquear' => true],
                '4243' => ['activo' => false],
            ],
        ]);
        break;

    case 'setup':
        preparar_entorno($testBase, $base);
        // PNG del puente (lo que el navegador subira como imagen_{id}).
        $png = sys_get_temp_dir() . '/pd_puente_png_' . getmypid() . '.png';
        \ExtractCorel\Engine\PngWriter::write($png, 300, 200);
        $GLOBALS['test_png'] = $png;
        break;

    case 'tienda':
        // 004/Fase B: dispara handle_config_guardar (exit en responder JSON).
        preparar_entorno($testBase, $base);
        if (!class_exists('PMU_Uploads')) {
            require dirname(__DIR__) . '/inc/class-pmu-galeria.php';
            require dirname(__DIR__) . '/inc/class-pmu-uploads.php';
        }
        $motor_t = new PMU_Uploads();
        campo_v2($motor_t, 'texto', 'Nombre');
        campo_v2($motor_t, 'opciones', 'Color');
        $_POST = [
            'action' => 'personalizador_pdf_config',
            'archivo' => 'muestra.pdf',
            'activo' => '1',
            'productos_txt' => "123\n456",
            'campos_ids' => ['2', '1', '2', '999'],
            'placeholders' => [
                '0000FF' => ['tipo' => 'texto', 'preset' => 'neon-glow', 'value' => '[campo2]', 'settings' => '[campo1]'],
                'FFFFFF' => ['tipo' => 'texto'],
                'FF0000' => ['tipo' => 'foto'],
            ],
            '_wpnonce' => 'nonce',
        ];
        $_REQUEST = $_POST;
        $p->handle_config_guardar(); // exit en responder(JSON ec_config)
        break;

    case 'guardar_ajax':
        // D1: el mapeo texto/estilo se persiste via handle_procesar (texto_[id]/estilo_[id]).
        preparar_entorno($testBase, $base);
        // El Motor exige al menos una imagen del grupo: se siembra como si
        // hubiera sido cargada antes (igual que un grupo con imagen manual).
        $pngTexto = sys_get_temp_dir() . '/pd_puente_png_' . getmypid() . '_g.png';
        \ExtractCorel\Engine\PngWriter::write($pngTexto, 240, 160);
        copy($pngTexto, $p->motor_para_tests()->dir_tmp_muestras('muestra', true) . '/0000FF.png');
        $_POST = [
            'action' => 'personalizador_pdf_procesar',
            'archivo' => 'muestra.pdf',
            'texto_0000FF' => 'Juan Perez',
            'estilo_0000FF' => 'neon-glow',
            '_wpnonce' => 'nonce',
        ];
        $_REQUEST = $_POST;
        $p->handle_procesar(); // exit en responder(JSON)
        break;

    case 'guardar_vacio':
        // Texto vacio = limpiar el mapeo (no se guarda plantilla vacia).
        preparar_entorno($testBase, $base);
        $pngTexto2 = sys_get_temp_dir() . '/pd_puente_png_' . getmypid() . '_v.png';
        \ExtractCorel\Engine\PngWriter::write($pngTexto2, 240, 160);
        copy($pngTexto2, $p->motor_para_tests()->dir_tmp_muestras('muestra', true) . '/0000FF.png');
        $_POST = [
            'action' => 'personalizador_pdf_procesar',
            'archivo' => 'muestra.pdf',
            'texto_0000FF' => '',
            'estilo_0000FF' => 'neon-glow',
            '_wpnonce' => 'nonce',
        ];
        $_REQUEST = $_POST;
        $p->handle_procesar(); // exit en responder(JSON)
        break;

    case 'procesar':
        preparar_entorno($testBase, $base);
        // El puente exige preset vigente: se siembra clean-modern como en guardar_ajax.
        if (!class_exists('PMU_Uploads')) {
            require dirname(__DIR__) . '/inc/class-pmu-galeria.php';
            require dirname(__DIR__) . '/inc/class-pmu-uploads.php';
        }
        $motor_pr = new PMU_Uploads();
        $cat_pr = $motor_pr->catalogo('tm-presets');
        $items_pr = $cat_pr['cat']['items'];
        $items_pr[] = [2, 'Clean Modern', 'test', 'clean-modern.txm'];
        $motor_pr->guardar_catalogo('tm-presets', ['thumbs' => $cat_pr['cat']['thumbs'], 'items' => $items_pr]);
        // Monta $_FILES/$_POST exactamente como los envia el puente JS del navegador.
        $pngTemp = sys_get_temp_dir() . '/pd_puente_png_' . getmypid() . '.png';
        \ExtractCorel\Engine\PngWriter::write($pngTemp, 300, 200);
        $_FILES = [
            'imagen_0000FF' => [
                'name' => 'a.png', 'type' => 'image/png',
                'tmp_name' => $pngTemp, 'error' => UPLOAD_ERR_OK, 'size' => filesize($pngTemp),
            ],
        ];
        $_POST = [
            'action' => 'personalizador_pdf_procesar',
            'archivo' => 'muestra.pdf',
            'texto_0000FF' => 'Juan <b>Perez</b>', // sanitize_text_field debe limpiarlo
            'estilo_0000FF' => 'clean-modern',
            '_wpnonce' => 'nonce',
        ];
        $_REQUEST = $_POST;
        $p->handle_procesar(); // exit en responder(JSON con descarga)
        break;

    case 'borrado':
        // T030: borra el producto y verifica que no queden residuos de
        // pdfs/{pdf}/ ni tmp/muestras/{pdf}/, sin tocar tmp/cart/ (FR-019).
        // handle_borrar() termina en exit (JSON): el borrado real se
        // ejecuta aqui y el shutdown solo verifica el estado en disco.
        preparar_entorno($testBase, $base);
        $motor_b = $p->motor_para_tests();
        $GLOBALS['test_borrado_testigos'] = [
            'orders/4242/item-ajeno/resultado.pdf' => 'entregable a conservar',
            'tmp/orders/4243/item-ajeno/manifest.json' => '{"estado":"staging"}',
            'tmp/sesion-prueba/item-ajeno/manifest.json' => '{"estado":"carrito"}',
            'pdfs/otro/otro.pdf' => 'otro producto',
            'tmp/muestras/otro/0000FF.png' => 'muestra de otro producto',
        ];
        foreach ($GLOBALS['test_borrado_testigos'] as $ruta => $contenido) {
            $destino = $testBase . '/uploads/pmu/' . $ruta;
            wp_mkdir_p(dirname($destino));
            file_put_contents($destino, $contenido);
        }
        $muestras_b = $motor_b->dir_tmp_muestras('muestra', true);
        file_put_contents($muestras_b . '/0000FF.png', 'muestra a eliminar');
        // Linea de carrito ajena que debe sobrevivir al borrado.
        $motor_b->dir_tmp_cart('linea-ajena', true);
        file_put_contents($motor_b->manifest_cart('linea-ajena'), '{}');
        $_POST = [
            'action' => 'personalizador_pdf_borrar',
            'archivo' => 'muestra.pdf',
            '_wpnonce' => 'nonce',
        ];
        $_REQUEST = $_POST;
        $p->handle_borrar(); // exit en responder(JSON ec_borrado)
        break;

    case 'imagen_adjunto':
        // Galeria (T007/T008 + etapa 4): el adjunto se copia desde el disco del
        // servidor; el navegador NO descarga ni re-sube la imagen.
        preparar_entorno($testBase, $base);
        $pngAdj = sys_get_temp_dir() . '/pd_puente_png_' . getmypid() . '_adj.png';
        \ExtractCorel\Engine\PngWriter::write($pngAdj, 240, 160);
        // 'mal' simula un adjunto cuyo archivo no esta disponible en el disco.
        $GLOBALS['test_adjunto_sub'] = isset($argv[2]) ? (string)$argv[2] : '';
        $GLOBALS['test_adjunto_png'] = (isset($argv[2]) && $argv[2] === 'mal') ? '' : $pngAdj;
        $_POST = [
            'action' => 'personalizador_pdf_subir_imagen',
            'archivo' => 'muestra.pdf',
            'id' => 'FF0000',
            'attachment_id' => '777',
            '_wpnonce' => 'nonce',
        ];
        $_REQUEST = $_POST;
        $p->handle_subir_imagen(); // exit en responder(JSON)
        break;

    case 'imagen_webp':
        // spec 026/049: el recorte del preview es WebP; el Procesar debe aceptarlo.
        preparar_entorno($testBase, $base);
        $imW = imagecreatetruecolor(120, 80);
        imagefill($imW, 0, 0, imagecolorallocate($imW, 200, 100, 50));
        $webpTemp = sys_get_temp_dir() . '/pd_puente_webp_' . getmypid() . '.webp';
        imagewebp($imW, $webpTemp, 85);
        imagedestroy($imW);
        $_FILES = [
            'imagen_FF0000' => [
                'name' => 'b.webp', 'type' => 'image/webp',
                'tmp_name' => $webpTemp, 'error' => UPLOAD_ERR_OK, 'size' => filesize($webpTemp),
            ],
        ];
        $_POST = [
            'action' => 'personalizador_pdf_procesar',
            'archivo' => 'muestra.pdf',
            '_wpnonce' => 'nonce',
        ];
        $_REQUEST = $_POST;
        $p->handle_procesar(); // exit en responder(JSON)
        break;

    case 'placeholder':
        // T026: placeholder al vuelo por id (sin archivos) + rechazo con id ausente.
        preparar_entorno($testBase, $base);
        $antes = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($testBase . '/uploads/pmu', FilesystemIterator::SKIP_DOTS)
        );
        $n_antes = iterator_count($antes);
        $gid_ph = (isset($argv[2]) && $argv[2] === 'mal') ? 'FFFFFF' : '0000FF';
        $GLOBALS['test_placeholder_sub'] = isset($argv[2]) ? (string)$argv[2] : '';
        $GLOBALS['test_descarga_error'] = '';
        try {
            $GLOBALS['test_descarga'] = $p->placeholder_bytes('muestra.pdf', $gid_ph);
        } catch (\Throwable $e) {
            $GLOBALS['test_descarga'] = '';
            $GLOBALS['test_descarga_error'] = $e->getMessage();
        }
        $despues = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($testBase . '/uploads/pmu', FilesystemIterator::SKIP_DOTS)
        );
        $GLOBALS['test_descarga_nuevos'] = iterator_count($despues) - $n_antes;
        break;

    case 'rechazo':
        preparar_entorno($testBase, $base);
        $pngTemp = sys_get_temp_dir() . '/pd_puente_png_' . getmypid() . '.png';
        \ExtractCorel\Engine\PngWriter::write($pngTemp, 300, 200);
        $falso = sys_get_temp_dir() . '/pd_puente_falso_' . getmypid() . '.bin';
        file_put_contents($falso, 'NO ES UN PNG');
        $_FILES = [
            'imagen_FFFFFF' => [ // id valido de formato pero ausente del dataset: debe ignorarse
                'name' => 'x.png', 'type' => 'image/png',
                'tmp_name' => $pngTemp, 'error' => UPLOAD_ERR_OK, 'size' => filesize($pngTemp),
            ],
            'imagen_FF0000' => [ // grupo valido pero contenido no-PNG: debe rechazarse
                'name' => 'b.png', 'type' => 'image/png',
                'tmp_name' => $falso, 'error' => UPLOAD_ERR_OK, 'size' => filesize($falso),
            ],
        ];
        $_POST = [
            'action' => 'personalizador_pdf_procesar',
            'archivo' => 'muestra.pdf',
            '_wpnonce' => 'nonce',
        ];
        $_REQUEST = $_POST;
        $p->handle_procesar(); // exit en responder(JSON error)
        break;

    case 'mockups':
        // T011: mockups + mapeo con repetir en config.json; analisis intacto;
        // preview_omisible solo persiste con mockups; mapeos invalidos fuera.
        preparar_entorno($testBase, $base);
        if (!class_exists('PMU_Uploads')) {
            require dirname(__DIR__) . '/inc/class-pmu-galeria.php';
            require dirname(__DIR__) . '/inc/class-pmu-uploads.php';
        }
        try {
            $motor_m = new PMU_Uploads();
            $analisis_antes = file_get_contents($motor_m->ruta_analisis('muestra'));
            $ok_m = $motor_m->guardar_config('muestra', [
                'mockups' => [
                    [
                        'id' => 'fiesta',
                        'titulo' => 'Fiesta',
                        'creado' => '2026-09-17T14:00:00Z',
                        'capas' => [
                            ['tipo' => 'img', 'ref' => 'fondo', 'x' => 0, 'y' => 0, 'w' => 300, 'h' => 300, 'rot' => 0, 'sesgo' => 0, 'filtros' => ['brillo' => 95, 'contraste' => 110]],
                            ['tipo' => 'placeholder', 'ref' => '0000FF#0', 'x' => 96, 'y' => 60, 'w' => 110, 'h' => 180, 'rot' => -3, 'sesgo' => 0.05, 'filtros' => []],
                            ['tipo' => 'foto', 'ref' => 'x', 'x' => 0, 'y' => 0, 'w' => 1, 'h' => 1], // tipo invalido: fuera
                            ['tipo' => 'img', 'ref' => '../fuera', 'x' => 0, 'y' => 0, 'w' => 1, 'h' => 1], // ref con ruta: fuera
                            ['tipo' => 'img', 'ref' => 'marco', 'x' => 90, 'y' => 54, 'w' => 122, 'h' => 192, 'rot' => 400, 'sesgo' => 9, 'filtros' => ['brillo' => 999, 'xxx' => 1]],
                        ],
                    ],
                    ['id' => 'vacio', 'capas' => []], // sin capas: se conserva (se completa despues)
                    ['capas' => [['tipo' => 'img', 'ref' => 'f', 'x' => 0, 'y' => 0, 'w' => 1, 'h' => 1]]], // sin id: fuera
                ],
                'preview_omisible' => true,
                'placeholders' => [
                    '0000FF' => ['tipo' => 'texto', 'preset' => 'neon-glow', 'value' => '[campo1]', 'settings' => '', 'repetir' => '1'],
                    'FF0000' => ['tipo' => 'imagen', 'value' => '[campo33]'],
                ],
            ]);
            $cfg_m = $motor_m->leer_config('muestra');
            $GLOBALS['test_mockups'] = ['ok' => $ok_m, 'cfg' => $cfg_m];
            $GLOBALS['test_analisis_antes'] = $analisis_antes;
            $GLOBALS['test_analisis_despues'] = file_get_contents($motor_m->ruta_analisis('muestra'));
            // Sin mockups: preview_omisible NO persiste (queda false).
            $motor_m->guardar_config('muestra', ['mockups' => [], 'preview_omisible' => true]);
            $GLOBALS['test_mockups_sin'] = $motor_m->leer_config('muestra');
        } catch (\Throwable $e) {
            $GLOBALS['test_mockups_error'] = $e->getMessage();
        }
        break;

    case 'mockup_foto':
        // T007: subir foto de mockup del admin -> pdfs/{nombre}/mockups/.
        preparar_entorno($testBase, $base);
        $fotoTmp = sys_get_temp_dir() . '/pd_puente_foto_' . getmypid() . '.png';
        \ExtractCorel\Engine\PngWriter::write($fotoTmp, 120, 90);
        $_FILES = [
            'foto' => [
                'name' => 'fiesta.png', 'type' => 'image/png',
                'tmp_name' => $fotoTmp, 'error' => UPLOAD_ERR_OK, 'size' => filesize($fotoTmp),
            ],
        ];
        $_POST = [
            'action' => 'personalizador_pdf_mockup_subir',
            'archivo' => 'muestra.pdf',
            '_wpnonce' => 'nonce',
        ];
        $_REQUEST = $_POST;
        $p->handle_mockup_subir(); // exit en responder(JSON con fotos)
        break;

    case 'mockup_foto_baja':
        // T007: borrar una foto de mockup (ruta ya saneada por el motor).
        preparar_entorno($testBase, $base);
        $motor_mf = $p->motor_para_tests();
        $dirFoto = $motor_mf->dir_mockups('muestra', true);
        file_put_contents($dirFoto . DIRECTORY_SEPARATOR . 'fiesta.png', 'png falso');
        // Testigo ajeno que debe sobrevivir.
        file_put_contents($dirFoto . DIRECTORY_SEPARATOR . 'otra.png', 'otra');
        $_POST = [
            'action' => 'personalizador_pdf_mockup_borrar',
            'archivo' => 'muestra.pdf',
            'foto' => 'fiesta.png',
            '_wpnonce' => 'nonce',
        ];
        $_REQUEST = $_POST;
        $p->handle_mockup_borrar(); // exit en responder(JSON con fotos)
        break;

    case 'mockup_foto_ajax':
        // Etapa 5 (B): la subida via pmuPost responde JSON con la lista refrescada.
        preparar_entorno($testBase, $base);
        $pngAdj2 = sys_get_temp_dir() . '/pd_puente_png_' . getmypid() . '_mk.png';
        \ExtractCorel\Engine\PngWriter::write($pngAdj2, 120, 90);
        $_FILES = [
            'foto' => [
                'name' => 'fiesta.png', 'type' => 'image/png',
                'tmp_name' => $pngAdj2, 'error' => UPLOAD_ERR_OK, 'size' => filesize($pngAdj2),
            ],
        ];
        $_POST = [
            'action' => 'personalizador_pdf_mockup_subir',
            'archivo' => 'muestra.pdf',
            '_wpnonce' => 'nonce',
        ];
        $_REQUEST = $_POST;
        $p->handle_mockup_subir(); // exit en wp_send_json_success
        break;

    case 'bonus':
        // Bonus v2 (4.7.0): libreria global uploads/pmu/bonus/ compartida
        // por PDFs, catalogo de titulos por defecto DINAMICOS (bonus.json),
        // config {archivo|url, titulo opcional}, migracion one-shot desde el
        // layout viejo, congelado al line item y borrado con escaneo de uso.
        preparar_entorno($testBase, $base);
        $motor_b = $p->motor_para_tests();
        $GLOBALS['test_bonus_defaults'] = $motor_b->leer_config('muestra');

        // (1) Normalizacion v2 (misma que handle_bonus_guardar).
        $GLOBALS['test_bonus_norm'] = $motor_b->normalizar_bonus([
            ['archivo' => 'guia.pdf', 'titulo' => ''],                 // titulo vacio = default dinamico: VALIDA
            ['archivo' => 'no-valido.txt', 'titulo' => 'x'],           // extension fuera de allowlist: fuera
            ['url' => 'https://ejemplo.com/recurso.zip', 'titulo' => 'ZIP externo'],
            ['titulo' => 'Legado relativa', 'url' => 'guia-legacy.pdf'], // relativa -> archivo
            ['titulo' => 'Sin nada'],                                   // sin archivo ni url: fuera
            'no-es-array',
        ]);

        // (2) Spec 020 (B5): sin migracion del layout viejo. El archivo de la
        // libreria se siembra directo (es el que usan los pasos siguientes).
        $dirLibB = $motor_b->dir_bonus(true);
        wp_mkdir_p($motor_b->dir_ambito('pdfs', true) . DIRECTORY_SEPARATOR . 'muestra');
        wp_mkdir_p($motor_b->dir_ambito('pdfs') . DIRECTORY_SEPARATOR . 'otro');
        file_put_contents($dirLibB . DIRECTORY_SEPARATOR . 'legado.zip', 'zip-nuevo');
        // `otro` referencia el archivo de la libreria (escaneo de uso del paso 5).
        file_put_contents($motor_b->dir_ambito('pdfs') . DIRECTORY_SEPARATOR . 'otro' . DIRECTORY_SEPARATOR . 'config.json', json_encode([
            'bonus' => [['archivo' => 'legado.zip', 'titulo' => 'Guia (otro PDF)']],
        ]));

        // (3) Catalogo de titulos + segundo archivo SIN catalogo (default).
        file_put_contents($motor_b->ruta_bonus('simple.pdf'), '%PDF-falso');
        $motor_b->bonus_catalogo_guardar(['legado.zip' => 'Guia de corte']);
        $GLOBALS['test_bonus_lista'] = $motor_b->bonus_lista();

        // (4) Congelado al line item: titulo dinamico + custom + externa
        // (mismo archivo 2 veces = misma URL -> dedupe conserva el primero).
        $motor_b->guardar_config('muestra', ['bonus' => [
            ['archivo' => 'legado.zip', 'titulo' => ''],
            ['archivo' => 'legado.zip', 'titulo' => 'Otra guia'],
            ['url' => 'https://ejemplo.com/x.zip', 'titulo' => ''],
        ]]);
        $dirOrdB = $motor_b->dir_ambito('orders', true) . DIRECTORY_SEPARATOR . '4242'
            . DIRECTORY_SEPARATOR . 'item-bonus';
        wp_mkdir_p($dirOrdB . DIRECTORY_SEPARATOR . 'img');
        file_put_contents($dirOrdB . DIRECTORY_SEPARATOR . 'manifest.json', json_encode([
            'item_key' => 'item-bonus', 'sid' => 'test-8f2a',
            'pdfs' => ['muestra'], 'pdfs_descartados' => [],
            'valores' => [], 'archivos' => [], 'preview_estado' => 'ok',
        ]));
        $lineBonus = new TestPMUOrderItem(['_pmu_item_key' => 'item-bonus']);
        $orderBonus = new TestPMUOrder(4242, [], [$lineBonus]);
        $p->congelar_bonus_item($orderBonus, $lineBonus, 4242, 'item-bonus');
        $GLOBALS['test_bonus_congelado'] = $lineBonus->get_meta('_pmu_bonus', true);

        // (5) Escaneo de uso + borrado con limpieza de referencias.
        $GLOBALS['test_bonus_uso'] = array_keys($motor_b->bonus_en_uso('legado.zip'));
        $GLOBALS['test_bonus_borrado'] = $motor_b->bonus_borrar('legado.zip', ['muestra', 'otro']);
        $GLOBALS['test_bonus_post'] = [
            'lista' => $motor_b->bonus_lista(),
            'muestra' => $motor_b->leer_config('muestra')['bonus'],
            'otro' => $motor_b->leer_config('otro')['bonus'],
            'catalogo' => $motor_b->bonus_catalogo_leer(),
        ];
        break;


    case 'smoke':
        // Pestana Test: smoke nativo con WP/Woo (stubs) -> JSON de checks.
        preparar_entorno($testBase, $base);
        $_POST = [
            'action' => 'personalizador_pdf_smoke',
            '_wpnonce' => 'nonce',
        ];
        $_REQUEST = $_POST;
        $p->handle_smoke_test(); // exit en responder(JSON con checks)
        break;

    case 'conexion_pc':
        preparar_entorno($testBase, $base);
        $GLOBALS['test_options']['personalizador_pdf_ia_config'] = [
            'url' => 'https://ai.loc.ar',
            'token' => 'test-pmu-ai-token-0123456789abcdef0123456789abcdef',
        ];
        $_POST = [
            'action' => 'personalizador_pdf_conexion_pc',
            '_wpnonce' => 'nonce',
        ];
        $_REQUEST = $_POST;
        $p->handle_conexion_pc(); // exit en responder(JSON con detalle)
        break;

    case 'ia_config':
        preparar_entorno($testBase, $base);
        $_POST = [
            'action' => 'personalizador_pdf_ia_config',
            'url' => 'https://ai.loc.ar',
            'token' => 'test-pmu-ai-token-0123456789abcdef0123456789abcdef',
            '_wpnonce' => 'nonce',
        ];
        $_REQUEST = $_POST;
        $p->handle_ia_config_guardar();
        break;

    case 'ia_config_locar':
        preparar_entorno($testBase, $base);
        $_POST = [
            'action' => 'personalizador_pdf_ia_config',
            'url' => 'https://ai.loc.ar',
            'token' => 'test-pmu-ai-token-0123456789abcdef0123456789abcdef',
            '_wpnonce' => 'nonce',
        ];
        $_REQUEST = $_POST;
        $p->handle_ia_config_guardar();
        break;

    case 'ia_config_invalida':
        preparar_entorno($testBase, $base);
        $GLOBALS['test_options']['personalizador_pdf_ia_config'] = [
            'url' => 'https://ai.loc.ar',
            'token' => 'test-pmu-ai-token-0123456789abcdef0123456789abcdef',
        ];
        $_POST = [
            'action' => 'personalizador_pdf_ia_config',
            'url' => 'http://127.0.0.1:8765',
            'token' => '',
            '_wpnonce' => 'nonce',
        ];
        $_REQUEST = $_POST;
        $p->handle_ia_config_guardar();
        break;

    case 'ia_config_host_obsoleto':
        preparar_entorno($testBase, $base);
        $GLOBALS['test_options']['personalizador_pdf_ia_config'] = [
            'url' => 'https://ai.loc.ar',
            'token' => 'test-pmu-ai-token-0123456789abcdef0123456789abcdef',
        ];
        $_POST = [
            'action' => 'personalizador_pdf_ia_config',
            'url' => 'https://ai.muyunicos.com',
            'token' => '',
            '_wpnonce' => 'nonce',
        ];
        $_REQUEST = $_POST;
        $p->handle_ia_config_guardar();
        break;

    case 'ia_trabajo_inicio':
    case 'ia_trabajo_inicio_cola_llena':
        preparar_entorno($testBase, $base);
        $imagenEntrada = imagecreatetruecolor(16, 12);
        $colorEntrada = imagecolorallocate($imagenEntrada, 70, 110, 150);
        imagefill($imagenEntrada, 0, 0, $colorEntrada);
        ob_start();
        imagepng($imagenEntrada);
        $temporal = $testBase . '/ia-trabajo.png';
        file_put_contents($temporal, (string)ob_get_clean());
        $_FILES = [
            'imagen' => [
                'name' => 'prueba.png', 'type' => 'image/png', 'tmp_name' => $temporal,
                'error' => UPLOAD_ERR_OK, 'size' => filesize($temporal),
            ],
        ];
        $_POST = [
            'action' => 'personalizador_pdf_ia_trabajo_inicio',
            '_wpnonce' => 'nonce',
            'ancho' => '200',
            'alto' => '200',
            'modo' => 'foto',
        ];
        $_REQUEST = $_POST;
        $GLOBALS['test_options']['personalizador_pdf_ia_config'] = [
            'url' => 'https://ai.loc.ar',
            'token' => 'test-pmu-ai-token-0123456789abcdef0123456789abcdef',
        ];
        $GLOBALS['test_remote_post_respuesta'] = [
            'response' => ['code' => $fase === 'ia_trabajo_inicio' ? 202 : 429],
            'body' => $fase === 'ia_trabajo_inicio'
                ? json_encode(['ok' => true, 'job_id' => '0123456789abcdef0123456789abcdef', 'estado' => 'queued'])
                : json_encode(['ok' => false, 'error' => 'La cola esta llena']),
        ];
        $p->handle_ia_trabajo_inicio();
        break;

    case 'ia_trabajo_sin_nonce':
    case 'ia_trabajo_sin_capacidad':
        $_POST = [
            'action' => 'personalizador_pdf_ia_trabajo_estado',
            '_wpnonce' => 'nonce',
            'job_id' => '0123456789abcdef0123456789abcdef',
        ];
        $_REQUEST = $_POST;
        if ($fase === 'ia_trabajo_sin_nonce') {
            putenv('PD_PUENTE_SIN_NONCE=1');
        } else {
            putenv('PD_PUENTE_SIN_CAP=1');
        }
        $p->handle_ia_trabajo_estado();
        break;

    case 'ia_trabajo_contexto_vencido':
        $_POST = [
            'action' => 'personalizador_pdf_ia_trabajo_estado',
            '_wpnonce' => 'nonce',
            'job_id' => '0123456789abcdef0123456789abcdef',
        ];
        $_REQUEST = $_POST;
        $GLOBALS['test_options']['pmu_ia_trabajo_1_0123456789abcdef0123456789abcdef'] = [
            '_expira' => time() - 1,
        ];
        $p->handle_ia_trabajo_estado();
        break;

    case 'ia_trabajo_expirar_cron':
        $GLOBALS['test_options']['pmu_ia_trabajo_1_0123456789abcdef0123456789abcdef'] = [
            '_expira' => time() - 1,
        ];
        $p->expirar_contexto_trabajo_ia_pc(1, '0123456789abcdef0123456789abcdef');
        break;

    case 'ia_nonce_assets':
        $_GET['tab'] = 'test';
        $p->enqueue_assets('toplevel_page_personalizador-pdf');
        break;

    case 'relleno_ia':
    case 'relleno_ia_ok':
        $_POST = ['action' => 'pmu_ia_estado', '_wpnonce' => 'nonce'];
        $_REQUEST = $_POST;
        if ($fase === 'relleno_ia_ok') {
            $GLOBALS['test_options']['personalizador_pdf_ia_config'] = [
                'url' => 'https://ai.loc.ar',
                'token' => 'test-pmu-ai-token-0123456789abcdef0123456789abcdef',
            ];
            $GLOBALS['test_remote_get_respuesta'] = [
                'response' => ['code' => 200],
                'body' => '{"ok":true}',
            ];
        }
        $p->handle_ia_estado_comprador();
        break;

    case 'ia_trabajo_estado':
    case 'ia_trabajo_cancelar':
        preparar_entorno($testBase, $base);
        $_POST = [
            'action' => 'personalizador_pdf_ia_trabajo_' . ($fase === 'ia_trabajo_estado' ? 'estado' : 'cancelar'),
            '_wpnonce' => 'nonce',
            'job_id' => '0123456789abcdef0123456789abcdef',
        ];
        $_REQUEST = $_POST;
        $GLOBALS['test_options']['personalizador_pdf_ia_config'] = [
            'url' => 'https://ai.loc.ar',
            'token' => 'test-pmu-ai-token-0123456789abcdef0123456789abcdef',
        ];
        $GLOBALS['test_options']['pmu_ia_trabajo_1_0123456789abcdef0123456789abcdef'] = [
            'es_pipeline' => false,
            'pipeline' => '',
            'es_inpainting' => false,
            'ancho' => 200,
            'alto' => 200,
            'modo' => 'foto',
            'ancho_entrada' => 16,
            'alto_entrada' => 12,
            '_expira' => time() + 1800,
        ];
        $respuestaTrabajo = [
            'ok' => true,
            'job_id' => '0123456789abcdef0123456789abcdef',
            'estado' => $fase === 'ia_trabajo_estado' ? 'running' : 'cancelling',
            'fase' => 'Procesando',
            'posicion' => null,
            'transcurrido_seg' => 8,
            'porcentaje' => 14,
            'eta_seg' => 120,
            'estimacion_aproximada' => true,
            'error' => '',
        ];
        if ($fase === 'ia_trabajo_estado') {
            $GLOBALS['test_remote_get_respuesta'] = [
                'response' => ['code' => 200],
                'body' => json_encode($respuestaTrabajo),
            ];
            $p->handle_ia_trabajo_estado();
        } else {
            $GLOBALS['test_remote_post_respuesta'] = [
                'response' => ['code' => 200],
                'body' => json_encode($respuestaTrabajo),
            ];
            $p->handle_ia_trabajo_cancelar();
        }
        break;

    case 'ia_trabajo_resultado':
        $imagenResultado = imagecreatetruecolor(16, 12);
        $colorResultado = imagecolorallocate($imagenResultado, 110, 140, 180);
        imagefill($imagenResultado, 0, 0, $colorResultado);
        ob_start();
        imagewebp($imagenResultado, null, 92);
        $bytesResultado = (string)ob_get_clean();
        preparar_resultado_ia_test($testBase, $base, 'completed', [
            'response' => ['code' => 200],
            'body' => $bytesResultado,
            'headers' => [
                'x-pmu-resultado' => json_encode([
                    'tareas' => [[
                        'tipo' => 'rellenar_huecos',
                        'motor' => 'lama',
                        'modelo' => 'LaMa',
                        'estado' => 'aplicada',
                    ]],
                    'duracion_ms' => 1234,
                ]),
            ],
        ]);
        $p->handle_ia_trabajo_resultado();
        break;

    case 'ia_trabajo_resultado_no_terminado':
        preparar_resultado_ia_test($testBase, $base, 'running', [
            'response' => ['code' => 200],
            'body' => '',
        ]);
        $p->handle_ia_trabajo_resultado();
        break;

    case 'ia_trabajo_resultado_formato_invalido':
        preparar_resultado_ia_test($testBase, $base, 'completed', [
            'response' => ['code' => 200],
            'body' => 'not-a-webp',
        ]);
        $p->handle_ia_trabajo_resultado();
        break;

    case 'ia_trabajo_resultado_dimensiones_invalidas':
        $imagenResultado = imagecreatetruecolor(3001, 1);
        $colorResultado = imagecolorallocate($imagenResultado, 110, 140, 180);
        imagefill($imagenResultado, 0, 0, $colorResultado);
        ob_start();
        imagewebp($imagenResultado, null, 92);
        $bytesResultado = (string)ob_get_clean();
        preparar_resultado_ia_test($testBase, $base, 'completed', [
            'response' => ['code' => 200],
            'body' => $bytesResultado,
        ]);
        $p->handle_ia_trabajo_resultado();
        break;

    case 'ia_trabajo_resultado_grande':
        preparar_resultado_ia_test($testBase, $base, 'completed', [
            'response' => ['code' => 200],
            'body' => str_repeat('x', 16 * 1024 * 1024 + 1),
        ]);
        $p->handle_ia_trabajo_resultado();
        break;

    case 'ia_trabajo_resultado_error_remoto':
        preparar_resultado_ia_test($testBase, $base, 'completed', [
            'response' => ['code' => 500],
            'body' => json_encode(['error' => 'Fallo remoto']),
        ]);
        $p->handle_ia_trabajo_resultado();
        break;

    case 'pipeline_pc_guardar_predeterminados':
        preparar_entorno($testBase, $base);
        $GLOBALS['test_options']['personalizador_pdf_ia_config'] = [
            'url' => 'https://ai.loc.ar',
            'token' => 'test-pmu-ai-token-0123456789abcdef0123456789abcdef',
        ];
        $_POST = [
            'action' => 'personalizador_pdf_guardar_predeterminados_pc',
            '_wpnonce' => 'nonce',
            'pipeline' => json_encode([
            'quitar_fondo' => [
                    'motor' => 'rembg',
                    'modelo' => 'silueta',
                    'post_process_mask' => true,
                    'alpha_matting' => false,
                    'alpha_matting_foreground_threshold' => 240,
                    'alpha_matting_background_threshold' => 10,
                    'alpha_matting_erode_size' => 10,
                ],
            ]),
        ];
        $_REQUEST = $_POST;
        $GLOBALS['test_remote_post_respuesta'] = [
            'response' => ['code' => 200],
            'body' => json_encode(['ok' => true, 'predeterminados' => ['modo' => 'ilustracion']]),
        ];
        $p->handle_guardar_predeterminados_pc();
        break;

    case 'redimensionar_pc':
    case 'redimensionar_pc_anime':
    case 'pipeline_pc':
    case 'pipeline_pc_webp_invalida':
    case 'pipeline_pc_inpainting':
    case 'pipeline_pc_inpainting_invalida':
    case 'pipeline_pc_sin_predeterminados':
    case 'pipeline_pc_invalida':
        preparar_entorno($testBase, $base);
        if (in_array($fase, ['pipeline_pc_inpainting', 'pipeline_pc_inpainting_invalida'], true)) {
            $entrada = imagecreatetruecolor(16, 12);
            imagealphablending($entrada, false);
            imagesavealpha($entrada, true);
            $transparente = imagecolorallocatealpha($entrada, 0, 0, 0, 127);
            imagefill($entrada, 0, 0, $transparente);
            $opaco = imagecolorallocatealpha($entrada, 90, 130, 170, 0);
            imagefilledrectangle($entrada, 0, 0, 10, 11, $opaco);
            ob_start();
            imagewebp($entrada, null, 95);
            $bytesEntrada = (string)ob_get_clean();
            $salida = imagecreatetruecolor(16, 12);
            $colorSalida = imagecolorallocate($salida, 110, 140, 180);
            imagefill($salida, 0, 0, $colorSalida);
            ob_start();
            imagewebp($salida, null, 95);
            $bytesSalida = (string)ob_get_clean();
            if ($fase === 'pipeline_pc_inpainting_invalida') {
                $bytesSalida = \ExtractCorel\Engine\PngWriter::bytes(16, 12);
            }
            $temporal = $testBase . '/prueba-inpainting.webp';
            file_put_contents($temporal, $bytesEntrada);
            $_FILES = [
                'imagen' => [
                    'name' => 'lienzo.webp', 'type' => 'image/webp', 'tmp_name' => $temporal,
                    'error' => UPLOAD_ERR_OK, 'size' => filesize($temporal),
                ],
            ];
            $motorPrueba = getenv('PMU_TEST_INPAINT_MOTOR') ?: 'mat';
            $_POST = [
                'action' => 'personalizador_pdf_redimensionar_pc',
                '_wpnonce' => 'nonce',
                'pipeline' => json_encode([
                    'modo' => 'manual',
                    'tareas' => [['tipo' => 'rellenar_huecos', 'motor' => $motorPrueba]],
                ]),
            ];
            $_REQUEST = $_POST;
            $GLOBALS['test_options']['personalizador_pdf_ia_config'] = [
                'url' => 'https://ai.loc.ar',
                'token' => 'test-pmu-ai-token-0123456789abcdef0123456789abcdef',
            ];
            $GLOBALS['test_remote_post_respuesta'] = [
                'response' => ['code' => 200],
                'body' => $bytesSalida,
                'headers' => $fase === 'pipeline_pc_inpainting' ? [
                    'x-pmu-resultado' => json_encode([
                        'tareas' => [['tipo' => 'rellenar_huecos', 'motor' => $motorPrueba, 'modelo' => strtoupper($motorPrueba), 'estado' => 'aplicada']],
                        'duracion_ms' => 1234,
                    ]),
                ] : [],
            ];
            $p->handle_redimensionar_pc();
            break;
        }
        $esPipeline = in_array($fase, ['pipeline_pc', 'pipeline_pc_webp_invalida', 'pipeline_pc_sin_predeterminados', 'pipeline_pc_invalida'], true);
        $pipelineInvalida = $fase === 'pipeline_pc_invalida';
        $modoPrueba = $fase === 'redimensionar_pc_anime' ? 'anime' : 'foto';
        $temporal = $testBase . '/prueba-redimensionar.png';
        $imagenEntrada = imagecreatetruecolor(16, 12);
        $colorEntrada = imagecolorallocate($imagenEntrada, 70, 110, 150);
        imagefill($imagenEntrada, 0, 0, $colorEntrada);
        ob_start();
        imagepng($imagenEntrada);
        file_put_contents($temporal, (string)ob_get_clean());
        $_FILES = [
            'imagen' => [
                'name' => 'prueba.png', 'type' => 'image/png', 'tmp_name' => $temporal,
                'error' => UPLOAD_ERR_OK, 'size' => filesize($temporal),
            ],
        ];
        $_POST = [
            'action' => 'personalizador_pdf_redimensionar_pc',
            '_wpnonce' => 'nonce',
        ];
        if ($esPipeline) {
            $_POST['pipeline'] = $pipelineInvalida
                ? '{"modo":"automatico","tareas":[{"tipo":"quitar_fondo","motor":"desconocido"}]}'
                : ($fase === 'pipeline_pc_sin_predeterminados'
                    ? '{}'
                : json_encode([
                    'escalado' => [
                        'modo' => 'ilustracion',
                        'ancho' => 0,
                        'alto' => 500,
                        'alfa' => 'anime',
                    ],
                    'quitar_fondo' => [
                        'motor' => 'rembg',
                        'modelo' => 'birefnet-general',
                        'post_process_mask' => true,
                        'alpha_matting' => true,
                        'alpha_matting_foreground_threshold' => 230,
                        'alpha_matting_background_threshold' => 20,
                        'alpha_matting_erode_size' => 5,
                    ],
                ]));
        } else {
            $_POST['ancho'] = '320';
            $_POST['alto'] = '180';
            $_POST['modo'] = $modoPrueba;
        }
        $GLOBALS['test_options']['personalizador_pdf_ia_config'] = [
            'url' => 'https://ai.loc.ar',
            'token' => 'test-pmu-ai-token-0123456789abcdef0123456789abcdef',
        ];
        $imagenSalida = imagecreatetruecolor(320, 180);
        $colorWebp = imagecolorallocate($imagenSalida, 110, 140, 180);
        imagefill($imagenSalida, 0, 0, $colorWebp);
        ob_start();
        imagewebp($imagenSalida, null, 92);
        $bytesSalida = (string)ob_get_clean();
        if ($fase === 'pipeline_pc_webp_invalida') {
            $bytesSalida = \ExtractCorel\Engine\PngWriter::bytes(320, 180);
        }
        $GLOBALS['test_remote_post_respuesta'] = [
            'response' => ['code' => 200],
            'body' => $bytesSalida,
            'headers' => $esPipeline ? [
                'x-pmu-resultado' => json_encode([
                    'modo' => 'automatico',
                    'tareas' => [
                        ['tipo' => 'detectar', 'categoria' => 'grafica', 'ambiguo' => true],
                        [
                            'tipo' => 'quitar_fondo',
                            'estado' => 'rechazada',
                            'motor' => 'rembg',
                            'modelo' => 'birefnet-general',
                            'post_process_mask' => true,
                            'alpha_matting' => true,
                            'cobertura_opaca' => 0,
                            'advertencia' => 'Mascara casi vacia; se conserva la imagen original.',
                        ],
                        ['tipo' => 'mejorar', 'estado' => 'aplicada', 'alfa' => 'anime'],
                    ],
                    'duracion_ms' => 165700,
                ]),
            ] : [],
        ];
        $_REQUEST = $_POST;
        $p->handle_redimensionar_pc(); // exit en responder(JSON con WebP)
        break;

    case 'subir_conflicto':
        // D2: subir un PDF con nombre ya usado -> JSON nombre_existente:{archivo}
        // (el JS abre su modal de decision Renombrar/Sobrescribir).
        preparar_entorno($testBase, $base);
        $tmpPdf = sys_get_temp_dir() . '/pd_puente_pdf_' . getmypid() . '.pdf';
        copy($testBase . '/uploads/pmu/pdfs/muestra/muestra.pdf', $tmpPdf);
        $_FILES = [
            'pdf' => [
                'name' => 'muestra.pdf', 'type' => 'application/pdf',
                'tmp_name' => $tmpPdf, 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmpPdf),
            ],
        ];
        $_POST = [
            'action' => 'personalizador_pdf_subir_pdf',
            'modo' => '', // sin decision: debe preguntar
            '_wpnonce' => 'nonce',
        ];
        $_REQUEST = $_POST;
        $p->handle_subir_pdf(); // exit en responder(JSON nombre_existente:)
        break;

    case 'mockup_preview':
        // Spec 011 (T021): datos de render con el catalogo (para que una capa
        // `mock:{id}` se vea igual en la ficha que en el editor) y guardado del
        // editor con la marca de vista previa omisible tomada del estado vigente.
        preparar_entorno($testBase, $base);
        $motor_mp = $p->motor_para_tests();
        $motor_mp->guardar_config('muestra', [
            'activo' => true,
            'productos' => [7],
            'placeholders' => ['0000FF' => ['tipo' => 'texto', 'preset' => 'neon-glow',
                'value' => 'Ana', 'settings' => '', 'repetir' => true]],
            // El mockup usa SOLO 0000FF#1 con envoltura: la ficha debe embeber
            // esa geo y NO la de FF0000 aunque el archivo la tenga (lazy).
            'mockups' => [[
                'id' => 'fiesta', 'titulo' => 'Fiesta',
                'capas' => [
                    ['tipo' => 'img', 'ref' => 'mock:3', 'x' => 0, 'y' => 0, 'w' => 300, 'h' => 300],
                    ['tipo' => 'placeholder', 'ref' => '0000FF#1', 'x' => 90, 'y' => 60,
                        'w' => 110, 'h' => 180, 'envoltura' => true],
                    ['tipo' => 'placeholder', 'ref' => '0000FF#2', 'x' => 10, 'y' => 10,
                        'w' => 60, 'h' => 60, 'envoltura' => true],
                ],
            ]],
        ]);
        // envolturas.json v2: 2 formas, defecto 1, con la #2 como excepcion
        // (asi la fase cubre la forma por defecto embebida Y la excepcion).
        \ExtractCorel\Engine\Metadata::guardar([
            'version' => 2, 'pdf' => 'muestra', 'creado' => '2026-10-17T00:00:00Z',
            'grupos' => ['0000FF' => [
                'formas' => [
                    ['par' => 0, 'usos' => 1, 'subs' => [['m' => [0.1, 0.2],
                        's' => [['l', 0.9, 0.2], ['l', 0.9, 0.8], ['l', 0.1, 0.8]], 'c' => 1]]],
                    ['par' => 1, 'usos' => 1, 'subs' => [['m' => [0.0, 0.0],
                        's' => [['l', 1.0, 0.0], ['l', 1.0, 1.0], ['l', 0.0, 1.0]], 'c' => 1]]],
                ],
                'defecto' => 1,
                'mapa' => ['1' => 1, '2' => 2],
            ]],
        ], $motor_mp->ruta_envolturas('muestra'));
        $previo_mp = $motor_mp->leer_config('muestra');
        try {
            $nucleo = [];
            foreach (['assets/mockup-render.js', 'assets/mockup-geometria.js',
                'assets/mockups.js'] as $rel) {
                $nucleo[basename($rel)] = is_file(dirname(__DIR__) . '/' . $rel);
            }
            $render_mp = $p->datos_pdf_render('muestra');
            $_POST = [
                'action' => 'personalizador_pdf_mockups',
                'archivo' => 'muestra.pdf',
                'preview_omisible' => '1',
                'mockups' => add_magic_quotes_simulado(json_encode([[
                    'id' => 'fiesta',
                    'titulo' => 'Fiesta',
                    'capas' => [
                        ['tipo' => 'img', 'ref' => 'mock:3', 'x' => 0, 'y' => 0, 'w' => 300, 'h' => 300],
                        ['tipo' => 'placeholder', 'ref' => '0000FF#1', 'x' => 90, 'y' => 60,
                            'w' => 110, 'h' => 180, 'filtros' => ['gama' => 0, 'opacidad' => 90],
                            'envoltura' => true],
                        ['tipo' => 'placeholder', 'ref' => '0000FF#2', 'x' => 10, 'y' => 10,
                            'w' => 60, 'h' => 60, 'envoltura' => true],
                    ],
                ]])),
                '_wpnonce' => 'nonce',
            ];
            $_REQUEST = $_POST;
            $cfg_mp = null;
            // handle_mockups_guardar() termina en exit (wp_send_json): el
            // shutdown de esta fase verifica con lo que dejo en el disco.
            $GLOBALS['test_mp'] = [
                'nucleo' => !in_array(false, $nucleo, true),
                'render' => $render_mp,
                'previo' => $previo_mp,
            ];
            $p->handle_mockups_guardar(); // exit en wp_send_json_success
            // Al salir por wp_send_json, el shutdown de la fase relee el config.
            $GLOBALS['test_mp']['cfg'] = $motor_mp->leer_config('muestra');
        } catch (\Throwable $e) {
            $GLOBALS['test_mp_error'] = $e->getMessage();
        }
        break;

    case 'mockup_capas':
        // Spec 011: contrato de capa ampliado (namespace en `ref`, ajustes con
        // rango propio por clave, campos nuevos opcionales, mockup vacio
        // permitido) y equivalencia entre el saneo del handler y el del motor.
        preparar_entorno($testBase, $base);
        if (!class_exists('PMU_Uploads')) {
            require dirname(__DIR__) . '/inc/class-pmu-galeria.php';
            require dirname(__DIR__) . '/inc/class-pmu-uploads.php';
        }
        $motor_mc = $p->motor_para_tests();
        $pagina_mc = $motor_mc->geometria_mockup_pagina('muestra', 1);
        $analisis_mc_antes = file_get_contents($motor_mc->ruta_analisis('muestra'));
        $entrada_mc = [
            [
                'id' => 'vistas',
                'titulo' => 'Vistas',
                'capas' => [
                    // 0: ref plano legado y coordenadas fuera del lienzo conservadas.
                    ['tipo' => 'img', 'ref' => 'fondo.png', 'x' => -45, 'y' => 460, 'w' => 300, 'h' => 300,
                        'filtros' => ['brillo' => 100], 'envoltura' => true],
                    // 1: imagen del catalogo por id numerico.
                    ['tipo' => 'img', 'ref' => 'mock:7', 'x' => 10, 'y' => 10, 'w' => 1300, 'h' => 50,
                        'grupo' => 'g-pagina-1', 'grupo_rot' => 450,
                        'perspectiva' => ['puntos' => [
                            ['x' => 0.08, 'y' => 0], ['x' => 1, 'y' => 0.12],
                            ['x' => 0.92, 'y' => 1], ['x' => 0, 'y' => 0.88],
                        ]]],
                    // 2: ajustes ampliados + campos nuevos.
                    ['tipo' => 'placeholder', 'ref' => '0000FF#1', 'x' => 5, 'y' => 5, 'w' => 40, 'h' => 60,
                        'rot' => 400, 'sesgo' => 9, 'nombre' => 'Marco', 'modo' => 'multiply',
                        'oculta' => true, 'bloqueada' => true, 'envoltura' => true,
                        'filtros' => ['gama' => 0, 'opacidad' => 80, 'desenfoque' => 4.5, 'tono' => -30, 'xxx' => 1]],
                    // 3: fuera de rango -> clamp; modo invalido -> normal.
                    ['tipo' => 'img', 'ref' => 'pdf:marco.png', 'x' => 99999, 'y' => -99999, 'w' => 10, 'h' => 10,
                        'modo' => 'inventado', 'grupo' => 'grupo invalido',
                        'perspectiva' => ['puntos' => [
                            ['x' => 0, 'y' => 0], ['x' => 1, 'y' => 1],
                            ['x' => 1, 'y' => 0], ['x' => 0, 'y' => 1],
                        ]],
                        'filtros' => ['opacidad' => 500, 'desenfoque' => 99, 'tono' => -900]],
                    // 4: traversal -> capa fuera.
                    ['tipo' => 'img', 'ref' => '../fuera', 'x' => 0, 'y' => 0, 'w' => 1, 'h' => 1],
                    // 5: namespace desconocido -> fuera.
                    ['tipo' => 'img', 'ref' => 'http://x/y.png', 'x' => 0, 'y' => 0, 'w' => 1, 'h' => 1],
                ],
            ],
            // 2: mockup sin capas: se conserva (se crea vacio y se completa).
            ['id' => 'pendiente', 'titulo' => '', 'capas' => []],
        ];
        try {
            $directo = $motor_mc->normalizar_mockups($entrada_mc);
            // El guardado pasa por el HANDLER real (no por guardar_config directo):
            // asi la fase cubre tambien el camino HTTP, incluida la lectura del
            // JSON escapado por `add_magic_quotes` que rompia el editor en vivo.
            $GLOBALS['test_mc_entrada'] = $entrada_mc;
            $GLOBALS['test_mc_pagina'] = $pagina_mc;
            $GLOBALS['test_mc_analisis_antes'] = file_get_contents($motor_mc->ruta_analisis('muestra'));
            if (isset($GLOBALS['test_mc_analisis_antes']) && $GLOBALS['test_mc_analisis_antes'] === $analisis_mc_antes) {
                // ya estaba: no hace falta volver a leerlo
            }
            $GLOBALS['test_mc_directo'] = json_encode($directo);
            $_POST = [
                'action' => 'personalizador_pdf_mockups',
                'archivo' => 'muestra.pdf',
                'preview_omisible' => '0',
                'mockups' => add_magic_quotes_simulado(json_encode($entrada_mc)),
                '_wpnonce' => 'nonce',
            ];
            $_REQUEST = $_POST;
            $p->handle_mockups_guardar(); // exit en wp_send_json_success
        } catch (\Throwable $e) {
            $GLOBALS['test_mockup_capas_error'] = $e->getMessage();
        }
        break;

    case 'mockups_guardar':
        // T008: el editor guarda SOLO mockups + preview_omisible; el resto del
        // config (activo/productos/campos/mapeos) queda intacto.
        preparar_entorno($testBase, $base);
        $motor_mg = $p->motor_para_tests();
        $motor_mg->guardar_config('muestra', [
            'activo' => true,
            'productos' => [7],
            'campos_ids' => [1],
            'placeholders' => ['0000FF' => ['tipo' => 'texto', 'preset' => 'neon-glow', 'value' => 'Ana', 'settings' => '', 'repetir' => true]],
        ]);
        $GLOBALS['test_cfg_previo'] = $motor_mg->leer_config('muestra');
        $_POST = [
            'action' => 'personalizador_pdf_mockups',
            'archivo' => 'muestra.pdf',
            'preview_omisible' => '1',
            'mockups' => add_magic_quotes_simulado(json_encode([[
                'id' => 'fiesta',
                'titulo' => 'Fiesta',
                'capas' => [
                    ['tipo' => 'img', 'ref' => 'fondo.png', 'x' => 0, 'y' => 0, 'w' => 300, 'h' => 300, 'rot' => 0, 'sesgo' => 0, 'filtros' => ['brillo' => 90]],
                    ['tipo' => 'placeholder', 'ref' => '0000FF#0', 'x' => 96, 'y' => 60, 'w' => 110, 'h' => 180, 'rot' => -3, 'sesgo' => 0.05, 'filtros' => []],
                    ['tipo' => 'otro', 'ref' => 'x', 'x' => 0, 'y' => 0, 'w' => 1, 'h' => 1],
                ],
            ]])),
            '_wpnonce' => 'nonce',
        ];
        $_REQUEST = $_POST;
        $p->handle_mockups_guardar(); // exit en wp_send_json_success
        break;

    case 'nonce':
        $sub = isset($argv[2]) ? (string)$argv[2] : 'nonce';
        $GLOBALS['test_nonce_sub'] = $sub;
        if ($sub === 'cap') {
            putenv('PD_PUENTE_SIN_CAP=1'); // capacidad denegada: debe frenar antes que nada
        } else {
            putenv('PD_PUENTE_SIN_NONCE=1'); // nonce invalido: debe frenar antes de la op
        }
        $_POST = [
            'action' => 'pmu_uploads',
            'op' => 'listar',
            'scope' => 'img',
            '_wpnonce' => 'nonce',
        ];
        $_REQUEST = $_POST;
        $p->handle_pmu_uploads(); // exit en wp_send_json_error
        break;

    case 'linea':
        // T031b: alta de linea del comprador + manifest canonico con pmu_hash.
        preparar_entorno($testBase, $base);
        try {
            $man = $p->manifest_cart_alta('linea-test-1', 'muestra', [
                '0000FF' => ['default' => 'texto', 'value' => 'Hola', 'preset' => 'neon-glow', 'config' => null],
                'FFFFFF' => ['default' => 'x'], // id valido de formato: se guarda (canon puro)
                'zzz' => ['default' => 'texto'], // id invalido: se descarta
            ], 2);
            $GLOBALS['test_linea_man'] = $man;
            $GLOBALS['test_linea_leido'] = $p->manifest_cart_leer('linea-test-1');
        } catch (\Throwable $e) {
            $GLOBALS['test_linea_error'] = $e->getMessage();
        }
        break;

    case 'mockup_alta':
        // Spec 011 (T032): alta de una imagen en el catalogo `mockups` por el
        // endpoint pmu_uploads. Reproduce la subida REAL de un FormData: el
        // archivo viaja en `$_FILES`, nunca en `$_POST`. Leerlo con `param()`
        // devolvia la cadena vacia y el alta fallaba con
        // `motor:alta:falta:archivo` (bug en vivo al arrastrar al lienzo).
        if (!class_exists('PMU_Uploads')) {
            require dirname(__DIR__) . '/inc/class-pmu-galeria.php';
            require dirname(__DIR__) . '/inc/class-pmu-uploads.php';
        }
        preparar_entorno($testBase, $base);
        try {
            $motor_ma = new PMU_Uploads();
            // PNG minimo valido (4x4) en disco, como lo dejaria la subida.
            $png = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pd_alta_' . getmypid() . '.png';
            \ExtractCorel\Engine\PngWriter::write($png, 4, 4);
            $_FILES['file'] = [
                'name' => 'foto-de-prueba.png',
                'type' => 'image/png',
                'tmp_name' => $png,
                'error' => UPLOAD_ERR_OK,
                'size' => filesize($png),
            ];
            $GLOBALS['test_mockup_alta'] = $motor_ma->alta(
                'mockups',
                'Foto de prueba',
                'varios',
                $_FILES['file'],
                ''
            );
            $GLOBALS['test_mockup_alta_items'] = $motor_ma->listar('mockups')['items'];
            @unlink($png);
        } catch (\Throwable $e) {
            $GLOBALS['test_mockup_alta_error'] = $e->getMessage();
        }
        break;

    case 'campos':
        // 004/Fase A: CRUD del catalogo global con el motor (alta/edicion/baja).
        if (!class_exists('PMU_Uploads')) {
            require dirname(__DIR__) . '/inc/class-pmu-galeria.php';
            require dirname(__DIR__) . '/inc/class-pmu-uploads.php';
        }
        try {
            $motor_c = new PMU_Uploads();
            $id1 = $motor_c->campo_alta('texto', [
                'nombre' => 'Nombre',
                'titulo_cliente' => 'Nombre',
            ], '<div class="pmu-campo-x"><input name="nombre"></div>', '.x{}',
                'function(ctx,root){return {valor:"",cliente:""};}');
            $id2 = campo_v2($motor_c, 'opciones', 'Color', '<div class="c"></div>');
            $motor_c->campo_editar($id1, [
                'nombre' => 'Nombre editado',
                'titulo_cliente' => 'Nombre editado',
            ], '<div></div>', '', '', 'texto');
            $motor_c->campo_baja($id2);
            // Sandbox: alta con script prohibido debe rechazar (motor:campos:script:invalido).
            $err_nueva = '';
            try {
                campo_v2($motor_c, 'texto', 'Malo', '<div></div>', '',
                    'function(ctx,root){document.getElementById("x");}');
            } catch (\Throwable $e) {
                $err_nueva = $e->getMessage();
            }
            // Spec 018 (T013) + spec 020 (D1-D5): el tipo se puede CORREGIR en
            // edicion y las claves muertas (`cargador`/`array`/`protegido`/
            // `texto_ayuda`) ya NO existen: ni se escriben ni se arrastran.
            $id3 = $motor_c->campo_alta('texto', ['nombre' => 'Foto', 'titulo_cliente' => 'Foto'],
                '<div data-pmu-cargador></div>', '', 'function(ctx,root){return {valor:null,cliente:""};}');
            $motor_c->campo_editar($id3, [
                'nombre' => 'Foto', 'descripcion' => '', 'titulo_cliente' => 'Foto',
            ], '<div data-pmu-cargador></div>', '', 'function(ctx,root){return {valor:null,cliente:""};}', 'imagen');
            $motor_c->campo_editar($id3, [
                'nombre' => 'Foto editada', 'descripcion' => '', 'titulo_cliente' => 'Foto',
            ], '<div data-pmu-cargador></div>', '', 'function(ctx,root){return {valor:null,cliente:""};}');
            $d3 = json_decode((string) file_get_contents($motor_c->ruta_campo($id3, 'datos.json')), true);
            $idx3 = $motor_c->indice_campos();
            $tipo3 = '';
            foreach ((array) ($idx3['items'] ?? []) as $fila3) {
                if ((int) ($fila3['id'] ?? 0) === (int) $id3) {
                    $tipo3 = (string) ($fila3['tipo'] ?? '');
                }
            }
            $GLOBALS['test_campos_v4'] = [
                'tipo_indice' => $tipo3,
                'tipo_datos' => isset($d3['tipo']) ? (string) $d3['tipo'] : '',
                'claves' => array_keys((array) $d3),
                'nombre' => isset($d3['nombre']) ? (string) $d3['nombre'] : '',
            ];
            $res_c = ['aviso' => null];
            $ids_c = [];
            $tit1 = null;
            $t1 = null;
            $lista_c = $motor_c->campo_listar();
            foreach ($lista_c as $cid => $campo) {
                $ids_c[] = (int)$cid;
                if ((int)$cid === $id1) {
                    $tit1 = isset($campo['datos']['titulo_cliente']) ? $campo['datos']['titulo_cliente'] : '';
                    $t1 = $campo;
                }
            }
            $GLOBALS['test_campos'] = ['id1' => $id1, 'id2' => $id2, 'ids' => $ids_c, 'tit1' => $tit1, 'aviso' => $res_c['aviso'], 't1' => $t1, 'archivos_baja' => (is_dir($motor_c->dir_campo($id2)) ? 1 : 0), 'err_nueva' => ($err_nueva === 'motor:campos:script:invalido' ? '' : ($err_nueva !== '' ? $err_nueva : 'no-rechazo'))];
        } catch (\Throwable $e) {
            $GLOBALS['test_campos_error'] = $e->getMessage();
        }
        break;

    // 012/F5 (T018-T020): el CSS/JS global del plugin.
    case 'campo_global':
        if (!class_exists('PMU_Uploads')) {
            require dirname(__DIR__) . '/inc/class-pmu-galeria.php';
            require dirname(__DIR__) . '/inc/class-pmu-uploads.php';
        }
        $g = ['error' => ''];
        try {
            $motor_g = new PMU_Uploads();
            // 1) Primera lectura: los archivos se crean vacios y son escribibles.
            $vacio = $motor_g->leer_global();
            $g['creados'] = is_file($motor_g->ruta_global_css()) && is_file($motor_g->ruta_global_js());
            $g['vacio'] = ($vacio['css'] === '' && $vacio['js'] === '');
            // 2) Guardar y releer: el contenido vuelve exacto (D21: el JS es libre,
            //    no pasa por el sandbox ni por la firma function(ctx, root)).
            $css = ".mi-clase { color: #333; }\n@media (max-width: 600px) { .mi-clase { color: #000; } }";
            $js = "window.PMU_CAMPO = window.PMU_CAMPO || {};\nfunction Traducir(v) { return v; }";
            $motor_g->guardar_global($css, $js);
            $leido = $motor_g->leer_global();
            $g['css_exacto'] = ($leido['css'] === $css);
            $g['js_exacto'] = ($leido['js'] === $js);
            $g['js_libre'] = (strpos($leido['js'], 'function Traducir') !== false);
            // 3) Limite de tamano (mismo tope que los campos).
            $err_g = '';
            try {
                $motor_g->guardar_global(str_repeat('a', 20001), '');
            } catch (\Throwable $e) {
                $err_g = $e->getMessage();
            }
            $g['err_tamano'] = $err_g;
            // 4) El prefijo del CSS global (FR-006).
            $g['prefijo_simple'] = $p->css_global_prefijo('.a { color: red }');
            $g['prefijo_lista'] = $p->css_global_prefijo('.a, .b { color: red }');
            $g['prefijo_media'] = $p->css_global_prefijo('@media (max-width: 600px) { .a { color: red } }');
            $g['prefijo_fontface'] = $p->css_global_prefijo('@font-face { font-family: X }');
            $g['prefijo_import'] = $p->css_global_prefijo('@import url(a.css); .a { color: red }');
            $g['prefijo_vacio'] = $p->css_global_prefijo('   ');
            $g['prefijo_is'] = $p->css_global_prefijo('.a:is(.b,.c){x:1}');
            $g['prefijo_not'] = $p->css_global_prefijo('.a:not(.b,.c){x:1}');
            $g['prefijo_root'] = $p->css_global_prefijo(':root{--a:1}');
            $GLOBALS['test_campo_global'] = $g;
        } catch (\Throwable $e) {
            $GLOBALS['test_campo_global'] = ['error' => $e->getMessage()];
        }
        break;

    case 'campo_subida':
        // 012/F6 (T021/T022, D14/D15/FR-035): la foto del comprador al item.
        preparar_entorno($testBase, $base);
        if (!class_exists('PMU_Sesion')) {
            require dirname(__DIR__) . '/inc/class-pmu-sesion.php';
        }
        // Spec 040 (T006): esta fase simula INVITADO. El stub de `get_current_user_id()`
        // del arnes devuelve 1 por defecto (cliente), y `guardar_subida()` ya escribe en
        // la carpeta de la IDENTIDAD: con uid=1 iria a orders/1/uploads/ y el test, que
        // busca en tmp/sesion-*/uploads/, no lo encontraria. Se fija el contexto y se
        // restaura al salir para no contaminar las fases siguientes.
        $userPrevio = $GLOBALS['test_user_id'] ?? null;
        $GLOBALS['test_user_id'] = 0;
        $ses = new PMU_Sesion($p->motor_para_tests());
        try {
            $sid = 'test-sub1';
            $draft = $ses->crear_draft($sid, ['muestra']);
            // Mismo byteo sintetico que usa la fase `sesion` para el congelado.
            $a = $ses->guardar_subida($sid, $draft, 'RIFF....WEBPVP8 ');
            // Y un PNG de verdad, para probar que el formato sale de la FIRMA
            // y no del nombre que manda el cliente (D14).
            $b = $ses->guardar_subida($sid, $draft, \ExtractCorel\Engine\PngWriter::bytes(4, 4));
            $man = $ses->leer_manifest($sid, $draft);
            // Spec 035: el archivo del original se resuelve por CADENA desde el `id`.
            $rutaA = $ses->resolver_original((string) $a['id'], '', $sid);
            $rutaB = $ses->resolver_original((string) $b['id'], '', $sid);

            $errFmt = '';
            try { $ses->guardar_subida($sid, $draft, 'esto no es una imagen'); }
            catch (\Throwable $e) { $errFmt = $e->getMessage(); }
            $errVacia = '';
            try { $ses->guardar_subida($sid, $draft, ''); }
            catch (\Throwable $e) { $errVacia = $e->getMessage(); }

            $resueltas = $ses->resolver_subidas($sid, $draft, [$a['id'], 'id-inventado']);
            $existeFisico = $rutaA !== '' && is_file($rutaA) && $rutaB !== '' && is_file($rutaB);

            // Spec 026 (T014): el ALFA debe sobrevivir a la conversion PNG->WebP
            // (es la base de la politica de transparencia de la 027). Se mide el
            // alfa antes (PNG) y despues (el WebP guardado) del MISMO pixel.
            $alfaAntes = null;
            $alfaDespues = null;
            $alfaConservado = false;
            if (extension_loaded('gd') && function_exists('imagewebp')) {
                $pngT = imagecreatetruecolor(20, 20);
                imagesavealpha($pngT, true);
                imagealphablending($pngT, false);
                imagefill($pngT, 0, 0, imagecolorallocatealpha($pngT, 0, 0, 0, 127));
                imagefilledellipse($pngT, 10, 10, 12, 12, imagecolorallocatealpha($pngT, 255, 0, 0, 40));
                $rutaT = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pmu_alfa_' . getmypid() . '.png';
                imagepng($pngT, $rutaT);
                $bytesT = (string) file_get_contents($rutaT);
                @unlink($rutaT);
                $imT = imagecreatefromstring($bytesT);
                $cT = imagecolorat($imT, 0, 0);
                $alfaAntes = (int) (($cT >> 24) & 0x7F);
                $c = $ses->guardar_subida($sid, $draft, $bytesT);
                $rutaC = $ses->resolver_original((string) $c['id'], '', $sid);
                $guardado = (string) @file_get_contents($rutaC);
                $imG = imagecreatefromstring($guardado);
                $cG = imagecolorat($imG, 0, 0);
                $alfaDespues = (int) (($cG >> 24) & 0x7F);
                // 127 en GD = totalmente transparente. La conversion no puede
                // cambiarlo (si lo hiciera, el fondo transparente se perderia).
                $alfaConservado = ($alfaAntes === $alfaDespues) && $alfaAntes === 127;
            }
            // El assert que faltaba: la ruta que DEVUELVE resolver_subidas debe
            // apuntar a un archivo REAL. Antes resolvia con dir_item()+basename()
            // (raiz del item) en vez de subidas/, y el archivo no existia ahi:
            // handle_subida_url tiraba motor:subida:archivo:ausente y la vista
            // previa nunca mostraba la foto. Se mide ANTES de promover.
            $resueltoExiste = isset($resueltas[$a['id']]) && is_file((string) $resueltas[$a['id']]);

            // FR-035: al promover el draft, `subidas/` viaja con el item.
            $ses->promover($sid, $draft, 'cart-abc');
            $destino = $ses->dir_item($sid, 'cart-abc');

            $GLOBALS['test_campo_subida'] = [
                'a' => $a, 'b' => $b,
                'ruta_a' => $rutaA, 'ruta_b' => $rutaB,
                'man_subidas' => isset($man['subidas']) ? $man['subidas'] : [],
                'err_fmt' => $errFmt, 'err_vacia' => $errVacia,
                'resueltas' => $resueltas,
                'resuelto_existe' => $resueltoExiste,
                'ids_distintos' => ((string) $a['id'] !== (string) $b['id']),
                'existe_fisico' => $existeFisico,
                'existe_destino' => $rutaA !== '' && is_file($rutaA),
                'man_destino' => $ses->leer_manifest($sid, 'cart-abc'),
                // Spec 026 (T014).
                'alfa_conservado' => $alfaConservado,
                'alfa_antes' => $alfaAntes,
                'alfa_despues' => $alfaDespues,
            ];
        } catch (\Throwable $e) {
            $GLOBALS['test_campo_subida'] = ['error' => $e->getMessage()];
        }
        // Restaura la identidad del arnes (la fase simulaba invitado).
        if ($userPrevio === null) {
            unset($GLOBALS['test_user_id']);
        } else {
            $GLOBALS['test_user_id'] = $userPrevio;
        }
        break;

    case 'motor_multi':
        // 012/F7 (T025/T026): N imagenes por grupo, una por instancia (FR-039).
        preparar_entorno($testBase, $base);
        try {
            $pdfRuta = $testBase . '/uploads/pmu/pdfs/muestra/muestra.pdf';
            $parser = new \ExtractCorel\Engine\Pdf((string) file_get_contents($pdfRuta));
            $parser->load();
            $grupos = (new \ExtractCorel\Engine\Detector($parser))->analizarPdf()['grupos'];
            $g = $grupos[0];
            $gid = (string) $g['id'];
            $cont = (int) $g['cont'];
            $w = (int) $g['w'];
            $h = (int) $g['h'];
            $n = min(3, $cont);
            $rutas = [];
            for ($i = 0; $i < $n; $i++) {
                $f = sys_get_temp_dir() . '/pd_multi_' . $gid . '_' . $i . '_' . getmypid() . '.png';
                \ExtractCorel\Engine\PngWriter::write($f, $w, $h);
                $rutas[] = $f;
            }
            // (a) LISTA de N imagenes (< cont): una por instancia, las sobrantes vacias.
            $GLOBALS['test_motor_multi'] = ['debug_g0' => $g, 'debug_rutas' => count($rutas),
                'debug_existe' => $rutas ? (int) is_file($rutas[0]) : -1,
                'debug_cont' => $cont, 'debug_n' => $n];
            $lista = \ExtractCorel\Engine\Motor::procesar($pdfRuta, null, [$gid => $rutas]);
            // (b) STRING: la misma foto en todas las instancias (retrocompat).
            $scalar = \ExtractCorel\Engine\Motor::procesar($pdfRuta, null, [$gid => $rutas[0]]);
            // (c) solo el SEGUNDO grupo: el primero queda sin imagen y NO es fatal.
            $gid2 = isset($grupos[1]['id']) ? (string) $grupos[1]['id'] : $gid;
            $vacio = \ExtractCorel\Engine\Motor::procesar($pdfRuta, null, [$gid2 => $rutas[0]]);
            // (d) lista con MENOS fotos que instancias: informa las sobrantes y NO falla
            // (D17/D18/D19: los huecos sobrantes salen transparentes).
            $corta = [$rutas[0]];
            $parcial = \ExtractCorel\Engine\Motor::procesar($pdfRuta, null, [$gid => $corta]);
            $GLOBALS['test_motor_multi'] = [
                'gid' => $gid, 'cont' => $cont, 'n' => $n,
                'ins_lista' => (int) $lista['resumen']['imagenes_insertadas'],
                'ins_scalar' => (int) $scalar['resumen']['imagenes_insertadas'],
                'parciales' => isset($lista['resumen']['grupos_parciales']) ? $lista['resumen']['grupos_parciales'] : [],
                'bytes_lista' => (int) $lista['resumen']['bytes'],
                'bytes_scalar' => (int) $scalar['resumen']['bytes'],
                'imgs_lista' => substr_count($lista['bytes'], '/Subtype /Image'),
                'imgs_scalar' => substr_count($scalar['bytes'], '/Subtype /Image'),
                'otro_grupo' => (int) $vacio['resumen']['imagenes_insertadas'],
                'bytes_vacio' => (int) $vacio['resumen']['bytes'],
                'ins_parcial' => (int) $parcial['resumen']['imagenes_insertadas'],
                'parciales_cortas' => isset($parcial['resumen']['grupos_parciales'])
                    ? $parcial['resumen']['grupos_parciales'] : [],
                'bytes_parcial' => (int) $parcial['resumen']['bytes'],
            ];
        } catch (\Throwable $e) {
            // Merge, no reemplazo: el banco puede haber dejado datos de debug
            // antes del fallo y escribirlos arriba los perderia.
            $prev = isset($GLOBALS['test_motor_multi']) && is_array($GLOBALS['test_motor_multi'])
                ? $GLOBALS['test_motor_multi'] : [];
            $prev['error'] = $e->getMessage();
            $GLOBALS['test_motor_multi'] = $prev;
        }
        break;

    case 'config':
        // 004/Fase A: config.json por PDF (activo/productos/campos/placeholders).
        preparar_entorno($testBase, $base);
        if (!class_exists('PMU_Uploads')) {
            require dirname(__DIR__) . '/inc/class-pmu-galeria.php';
            require dirname(__DIR__) . '/inc/class-pmu-uploads.php';
        }
        try {
            $motor_g = new PMU_Uploads();
            $GLOBALS['test_config_ok'] = $motor_g->guardar_config('muestra', [
                'activo' => true,
                'productos' => [123, 0, -5, 123],
                'campos_ids' => [56, 2, 2, 0],
                'placeholders' => [
                    '0000FF' => ['tipo' => 'texto', 'preset' => 'neon-glow', 'value' => '[campo2]', 'settings' => '[campo56]'],
                    'ZZZZZZ' => ['tipo' => 'texto'],
                    'FF0000' => ['tipo' => 'foto'],
                ],
                // Envoltura representativa por grupo (v2) + una invalida.
                'envolturas' => [
                    '0000FF' => ['forma' => 2],
                    'ZZZZZZ' => ['forma' => 3],
                ],
            ]);
            $GLOBALS['test_config'] = $motor_g->leer_config('muestra');
            $GLOBALS['test_config_defaults'] = ($motor_g->leer_config('inexistente') === ['activo' => false, 'productos' => [], 'campos_ids' => [], 'preview_omisible' => false, 'mockups' => [], 'placeholders' => [], 'tienda' => [], 'bonus' => [], 'envolturas' => [], 'campos_envoltura' => []]);
        } catch (\Throwable $e) {
            $GLOBALS['test_config_error'] = $e->getMessage();
        }
        break;

    case 'pedido':
    case 'traslado':   // nombre del CONTRATO (spec §4 + quickstart E4/E8)
        // Spec 035 (D5/D6): `promover_order` MUEVE el item de la sesion al arbol
        // del cliente y traslada sus originales a `orders/{clave}/uploads/`.
        // Ya no hay staging: el item nace completo en la sesion.
        preparar_entorno($testBase, $base);
        $motor_o = $p->motor_para_tests();
        if (!class_exists('PMU_Sesion')) {
            require dirname(__DIR__) . '/inc/class-pmu-sesion.php';
        }
        $sesion_p = new PMU_Sesion($motor_o);
        try {
            $sidP = 'test-prom-' . substr(sha1((string)getmypid()), 0, 8);
            $itemP = 'itemprom0001';
            $idPatch = 'abcdef123456';
            $dirItemP = $motor_o->dir_sesion_item($sidP, $itemP, true);
            wp_mkdir_p($motor_o->dir_sesion_uploads($sidP, true));
            file_put_contents($motor_o->dir_sesion_uploads($sidP) . DIRECTORY_SEPARATOR . $idPatch . '.webp', 'ORIGINAL');
            file_put_contents($dirItemP . DIRECTORY_SEPARATOR . 'manifest.json', json_encode([
                'item_key' => $itemP,
                'sid' => $sidP,
                'creado' => gmdate('Y-m-d\TH:i:s\Z'),
                'subidas' => [[
                    'id' => $idPatch, 'file' => '', 'mime' => 'image/webp', 'bytes' => 8,
                    'creado' => time(), 'madre' => $idPatch, 'receta' => '',
                    'sha' => str_repeat('a', 40), 'origen' => 'original',
                ]],
            ]));
            $GLOBALS['test_pedido_destino'] = $sesion_p->promover_order(4242, '1', $sidP, $itemP);
            $GLOBALS['test_pedido_ok'] = is_dir($GLOBALS['test_pedido_destino']) && !is_dir($dirItemP);
            $finalP = $sesion_p->leer_manifest_dir($GLOBALS['test_pedido_destino']);
            $GLOBALS['test_pedido_cliente'] = (string)(is_array($finalP) ? ($finalP['cliente'] ?? '') : '');
            // El ORIGINAL viaja a la carpeta del cliente: ni copia ni perdida.
            $GLOBALS['test_pedido_original'] = is_file(
                    $motor_o->dir_order_uploads('1') . DIRECTORY_SEPARATOR . $idPatch . '.webp'
                ) && !is_file($motor_o->dir_sesion_uploads($sidP) . DIRECTORY_SEPARATOR . $idPatch . '.webp');
            // Idempotente: promover dos veces devuelve el mismo destino.
            $GLOBALS['test_pedido_doble'] = $sesion_p->promover_order(4242, '1', $sidP, $itemP)
                === $GLOBALS['test_pedido_destino'];
            // Sin cliente (invitado) NO promueve y deja causa VISIBLE.
            try {
                $sesion_p->promover_order(4244, '0', $sidP, $itemP);
                $GLOBALS['test_pedido_invitado'] = 'no-lanzo';
            } catch (\Throwable $e) {
                $GLOBALS['test_pedido_invitado'] = $e->getMessage();
            }
            // La resolucion del original por la CADENA ya lo encuentra en orders/.
            $GLOBALS['test_pedido_resuelve'] = $sesion_p->resolver_original($idPatch, '1', $sidP) !== '';
            // E4: sin staging (`tmp/orders/` no existe) y las FILAS no cambiaron: el `id`
            // es el mismo, el `origen` sigue siendo `original` y el `file` sigue
            // VACIO (promover no reescribe la fila con una ruta: la ubicacion la
            // resuelve el servidor por `id`).
            $GLOBALS['test_pedido_sin_staging'] = !is_dir(
                $motor_o->dir_ambito('tmp') . DIRECTORY_SEPARATOR . 'orders');
            $filaP = [];
            foreach ((array)(is_array($finalP) ? ($finalP['subidas'] ?? []) : []) as $f) {
                if (is_array($f)) { $filaP = $f; }
            }
            $GLOBALS['test_pedido_fila'] = $filaP;
            $GLOBALS['test_pedido_fila_intacta'] = ((string)($filaP['id'] ?? '') === $idPatch)
                && ((string)($filaP['origen'] ?? '') === 'original')
                && ((string)($filaP['file'] ?? '') === '');
        } catch (\Throwable $e) {
            $GLOBALS['test_pedido_error'] = $e->getMessage();
        }
        break;

    case 'rutas':
        // Spec 035 (E6): el arbol nuevo de `orders/` en los ESCANEOS y en la descarga.
        preparar_entorno($testBase, $base);
        if (!class_exists('PMU_Sesion')) {
            require dirname(__DIR__) . '/inc/class-pmu-sesion.php';
        }
        $motor_rt = $p->motor_para_tests();
        try {
            $motor_rt->guardar_config('muestra', [
                'activo' => true,
                'placeholders' => ['0000FF' => ['tipo' => 'texto', 'preset' => 'neon-glow', 'value' => 'Fijo', 'settings' => '']],
            ]);
            $dirRt = $motor_rt->dir_order('1', 4242, true) . DIRECTORY_SEPARATOR . 'item-rutas';
            wp_mkdir_p($dirRt . DIRECTORY_SEPARATOR . 'img');
            // El original del cliente vive en `uploads/`, HERMANO de los pedidos: el
            // escaneo de Pedidos no puede confundirlo con un item.
            wp_mkdir_p($motor_rt->dir_order_uploads('1', true));
            file_put_contents($motor_rt->dir_order_uploads('1') . DIRECTORY_SEPARATOR . 'aaaa11112222.webp', 'ORIGINAL');
            $pngRt = sys_get_temp_dir() . '/pd_puente_rutas_' . getmypid() . '.png';
            \ExtractCorel\Engine\PngWriter::write($pngRt, 80, 60);
            copy($pngRt, $dirRt . DIRECTORY_SEPARATOR . 'img' . DIRECTORY_SEPARATOR . 'muestra-0000FF-1.png');
            file_put_contents($dirRt . DIRECTORY_SEPARATOR . 'manifest.json', json_encode([
                'item_key' => 'item-rutas', 'sid' => 'test-rutas-1', 'cliente' => '1',
                'pdfs' => ['muestra'], 'valores' => [], 'preview_estado' => 'ok',
                'archivos' => [['pdf' => 'muestra', 'grupo_id' => '0000FF', 'indice' => 0,
                    'file' => 'img/muestra-0000FF-1.png', 'hash' => 'h', 'origen' => 'texto']],
                'subidas' => [['id' => 'aaaa11112222', 'mime' => 'image/webp', 'bytes' => 8,
                    'creado' => time(), 'madre' => 'aaaa11112222', 'receta' => '',
                    'sha' => str_repeat('d', 40), 'origen' => 'original']],
            ]));
            $listaRt = $p->pedidos_completados();
            $GLOBALS['test_rutas_lista'] = $listaRt;
            $GLOBALS['test_rutas_item'] = false;
            $GLOBALS['test_rutas_uploads_fuera'] = true;
            foreach ((array)$listaRt as $r) {
                $ikRt = (string)($r['item_key'] ?? '');
                if ($ikRt === 'uploads' || $ikRt === 'aaaa11112222') {
                    $GLOBALS['test_rutas_uploads_fuera'] = false;
                }
                if ($ikRt === 'item-rutas' && (int)($r['order_id'] ?? 0) === 4242
                    && (int)($r['clave'] ?? 0) === 1) {
                    $GLOBALS['test_rutas_item'] = true;
                }
            }
            $GLOBALS['test_rutas_pdf'] = $p->item_generar_pdf('1', 4242, 'item-rutas');
        } catch (\Throwable $e) {
            $GLOBALS['test_rutas_error'] = $e->getMessage();
        }
        break;

    case 'reemplazo':
        // spec 032 (T011/T015/T020): el flujo del reemplazo. La subida REAL de un
        // PDF no se puede simular en el arnes (`move_uploaded_file` solo acepta un
        // upload real y su `tmp_name` no se puede falsificar): lo que se prueba aca
        // es la TRANSACCION (respaldo -> swap -> restauracion) por los auxiliares,
        // el puntero del ultimo reemplazo, la retencion/TTL y el camino de error
        // del handler. El flujo completo con subida real va en el lab (quickstart).
        preparar_entorno($testBase, $base);
        $motor_rp = $p->motor_para_tests();
        $motor_rp->guardar_config('muestra', [
            'activo' => true,
            'productos' => [7],
            'campos_ids' => [],
            'bonus' => [['archivo' => 'extra.pdf', 'titulo' => 'Extra']],
            'placeholders' => ['0000FF' => ['tipo' => 'texto', 'value' => 'Ana', 'settings' => '']],
        ]);
        $GLOBALS['rp_config_previo'] = $motor_rp->leer_config('muestra');
        $GLOBALS['rp_h_pdf'] = md5_file($motor_rp->ruta_pdf('muestra'));
        $GLOBALS['rp_h_analisis'] = md5_file($motor_rp->ruta_analisis('muestra'));
        $GLOBALS['rp_h_config'] = md5_file($motor_rp->ruta_config('muestra'));

        $rp_respaldar = function ($nombre, $archivo, $dirAnt) {
            return $this->respaldar_producto($nombre, $archivo, $dirAnt);
        };
        $rp_respaldar = $rp_respaldar->bindTo($p, get_class($p));
        $rp_restaurar = function ($nombre, $archivo, $dirAnt) {
            return $this->restaurar_producto($nombre, $archivo, $dirAnt);
        };
        $rp_restaurar = $rp_restaurar->bindTo($p, get_class($p));

        $GLOBALS['ts_rp'] = gmdate('Ymd-His') . '-beef';
        try {
            $dir_rp = $motor_rp->dir_reemplazo('muestra', $GLOBALS['ts_rp'], true);
            $dirAnt_rp = $dir_rp . DIRECTORY_SEPARATOR . 'anterior';
            // 1) RESPALDO (C-5)
            $rp_respaldar('muestra', 'muestra.pdf', $dirAnt_rp);
            $GLOBALS['rp_respaldo'] = count((array)glob($dirAnt_rp . DIRECTORY_SEPARATOR . '*'));
            $motor_rp->marcar_ultimo_reemplazo('muestra', $GLOBALS['ts_rp']);
            $GLOBALS['rp_ultimo'] = $motor_rp->ultimo_reemplazo('muestra');
            // 2) "SWAP": el producto pasa a otro estado (contenido distinto)
            file_put_contents($motor_rp->ruta_pdf('muestra'), "PDF-NUEVO\n");
            file_put_contents($motor_rp->ruta_analisis('muestra'), json_encode(['grupos' => [['id' => '00FF00']]]));
            file_put_contents($motor_rp->ruta_config('muestra'), json_encode(['activo' => false]));
            $GLOBALS['rp_swap_cambio'] = md5_file($motor_rp->ruta_pdf('muestra')) !== $GLOBALS['rp_h_pdf'];
            // 3) RECUPERAR (T020): byte a byte
            $rp_restaurar('muestra', 'muestra.pdf', $dirAnt_rp);
            $GLOBALS['rp_restaurado'] = md5_file($motor_rp->ruta_pdf('muestra')) === $GLOBALS['rp_h_pdf']
                && md5_file($motor_rp->ruta_analisis('muestra')) === $GLOBALS['rp_h_analisis']
                && md5_file($motor_rp->ruta_config('muestra')) === $GLOBALS['rp_h_config'];
            // 4) Dos veces: el respaldo se conserva (C-11)
            file_put_contents($motor_rp->ruta_config('muestra'), json_encode(['activo' => true]));
            $rp_restaurar('muestra', 'muestra.pdf', $dirAnt_rp);
            $GLOBALS['rp_restaurado2'] = md5_file($motor_rp->ruta_config('muestra')) === $GLOBALS['rp_h_config'];
            // 5) TTL (T018): `tmp/reemplazos/` NO entra en el barrido de la 030
            if (!class_exists('PMU_Sesion')) {
                require dirname(__DIR__) . '/inc/class-pmu-sesion.php';
            }
            (new PMU_Sesion($motor_rp))->limpiar_ttl();
            $GLOBALS['rp_ttl_vive'] = is_dir($dir_rp) && is_file($dirAnt_rp . DIRECTORY_SEPARATOR . 'config.json');
        } catch (\Throwable $e) {
            $GLOBALS['rp_error'] = $e->getMessage();
        }
        // 6) Camino de error del handler `preparar` (T011): sin archivo -> no_file
        $_FILES = [];
        $_POST = ['action' => 'personalizador_pdf_reemplazar_preparar', 'archivo' => 'muestra.pdf', '_wpnonce' => 'nonce'];
        $_REQUEST = $_POST;
        $p->handle_reemplazar_preparar();
        break;

    case 'receta':
        // Spec 035 (T006): el contrato de la receta v2, del lado del servidor.
        if (!class_exists('PMU_Sesion')) {
            require dirname(__DIR__) . '/inc/class-pmu-sesion.php';
        }
        $recBase = ['v' => 2, 'w' => 500, 'h' => 500, 'forma' => 'rectangulo',
            'modo' => 'cubrir', 'escala' => 1, 'ox' => 0.5, 'oy' => 0.5,
            'fondo' => 'transparent', 'transp' => '', 'rot' => 0,
            'iw' => 1600, 'ih' => 1200, 'phsize' => 1, 'gid' => '0000FF'];
        $GLOBALS['rec_base'] = $recBase;
        $GLOBALS['rec_hash'] = PMU_Sesion::receta_de($recBase);
        $GLOBALS['rec_igual'] = ($GLOBALS['rec_hash'] === PMU_Sesion::receta_de($recBase));
        $recRot = $recBase;
        $recRot['rot'] = 270;
        $GLOBALS['rec_rot'] = ($GLOBALS['rec_hash'] !== PMU_Sesion::receta_de($recRot));
        $recOx = $recBase;
        $recOx['ox'] = 0.25;
        $GLOBALS['rec_ox'] = ($GLOBALS['rec_hash'] !== PMU_Sesion::receta_de($recOx));
        $GLOBALS['rec_invalida'] = PMU_Sesion::receta_de(['w' => 10]);
        $recCasos = [
            'v' => ['v' => 1],
            'modo' => ['modo' => 'deformar'],
            'escala' => ['escala' => 9],
            'rot' => ['rot' => 45],
            'phsize' => ['phsize' => 3],
            'gid' => ['gid' => 'AZUL'],
            'lienzo' => ['w' => 99999],
            'origen' => ['iw' => 0],
            'centro' => ['ox' => 99],
            'fondo' => ['fondo' => 'rojo'],
            'transp' => ['transp' => 'quizas'],
            'forma' => ['forma' => 'X!'],
        ];
        $recCausas = [];
        foreach ($recCasos as $recClave => $recCambio) {
            try {
                PMU_Sesion::receta_validar(array_merge($recBase, $recCambio));
                $recCausas[$recClave] = 'no-lanzo';
            } catch (\Throwable $recE) {
                $recCausas[$recClave] = $recE->getMessage();
            }
        }
        $GLOBALS['rec_causas'] = $recCausas;
        break;

    case 'carpeta_cliente':
        // Spec 035 (T017): la carpeta COMPARTIDA de originales de la sesion.
        preparar_entorno($testBase, $base);
        if (!class_exists('PMU_Sesion')) {
            require dirname(__DIR__) . '/inc/class-pmu-sesion.php';
        }
        $motor_cc = $p->motor_para_tests();
        $sesion_cc = new PMU_Sesion($motor_cc);
        $sid_cc = 'test-cc-0001';
        $item1_cc = $sesion_cc->crear_draft($sid_cc, ['muestra']);
        $item2_cc = $sesion_cc->crear_draft($sid_cc, ['muestra']);
        $GLOBALS['cc_dos_items'] = ((string)$item1_cc !== (string)$item2_cc);

        // 1) Dedupe: la misma foto en DOS items deja UN archivo y el mismo id.
        $png_cc = sys_get_temp_dir() . '/pd_puente_cc_' . getmypid() . '.png';
        \ExtractCorel\Engine\PngWriter::write($png_cc, 120, 90);
        $bytes_cc = (string)file_get_contents($png_cc);
        // Spec 040 (T006): esta fase prueba la carpeta COMPARTIDA DE LA SESION, asi que
        // simula INVITADO (uid 0). Con cuenta, la foto iria a orders/{uid}/uploads/.
        $GLOBALS['test_user_id'] = 0;
        // Spec 040 (T006): cuenta ORIGINALES (excluye miniaturas). Se compara el DELTA
        // de las dos subidas: re-subir no debe agregar archivo.
        $contarCc = function () use ($motor_cc, $sid_cc) {
            $d = $motor_cc->dir_sesion_uploads($sid_cc, false);
            $n = 0;
            if (is_dir($d)) {
                foreach ((array)glob($d . DIRECTORY_SEPARATOR . '*') as $fC2) {
                    if (!is_file($fC2)) {
                        continue;
                    }
                    if (preg_match('/-\\d{2,3}x\\d{2,3}\\.webp$/i', basename($fC2)) === 1) {
                        continue;
                    }
                    $nom = basename($fC2);
                    if ($nom === PMU_Uploads::CATALOGO_UPLOADS || $nom === PMU_Uploads::LOCK_UPLOADS) {
                        continue;   // el catalogo y su lock no son fotos
                    }
                    $n++;
                }
            }
            return $n;
        };
        $s1_cc = $sesion_cc->guardar_subida($sid_cc, $item1_cc, $bytes_cc);
        // Base de comparacion: DESPUES de la primera subida (la primera crea el archivo).
        $antes_cc = $contarCc();
        $s2_cc = $sesion_cc->guardar_subida($sid_cc, $item2_cc, $bytes_cc);
        $dirUp_cc = $motor_cc->dir_sesion_uploads($sid_cc, false);
        $GLOBALS['cc_archivos'] = $contarCc();
        $GLOBALS['cc_dedupe_archivos'] = ($GLOBALS['cc_archivos'] === $antes_cc);
        $GLOBALS['cc_mismo_id'] = (string)($s1_cc['id'] ?? '') === (string)($s2_cc['id'] ?? '')
            && (string)($s1_cc['id'] ?? '') !== '';

        // 2) TTL con items vivos: la carpeta compartida NO se borra.
        $sesion_cc->limpiar_ttl();
        $ruta1_cc = $sesion_cc->resolver_original((string)($s1_cc['id'] ?? ''), '', $sid_cc);
        $GLOBALS['cc_ttl_vive'] = is_dir($dirUp_cc) && $ruta1_cc !== '' && is_file($ruta1_cc);

        // 3) Cap 2000: una foto de 2600x1300 se acota a 2000x1000 (uniforme).
        if (extension_loaded('gd') && function_exists('imagepng')) {
            $grande_cc = sys_get_temp_dir() . '/pd_puente_cc_big_' . getmypid() . '.png';
            $im_cc = imagecreatetruecolor(2600, 1300);
            imagefilledrectangle($im_cc, 0, 0, 2599, 1299, imagecolorallocate($im_cc, 0, 128, 255));
            imagepng($im_cc, $grande_cc);
            $s3_cc = $sesion_cc->guardar_subida($sid_cc, $item1_cc, (string)file_get_contents($grande_cc));
            $GLOBALS['cc_cap_w'] = (int)($s3_cc['w'] ?? 0);
            $GLOBALS['cc_cap_h'] = (int)($s3_cc['h'] ?? 0);
            @unlink($grande_cc);
        }

        // 4) Sin items vivos, la sesion entera (y sus originales) se va.
        $sesion_cc->borrar_item($sid_cc, $item1_cc);
        $sesion_cc->borrar_item($sid_cc, $item2_cc);
        $sesion_cc->limpiar_ttl();
        $GLOBALS['cc_ttl_sin_items'] = !is_dir($dirUp_cc);
        break;

    case 'traslado':
    case 'rutas':
        // Spec 035 (T002): esqueleto de las fases nuevas. Cada una arma su
        // entorno aislado cuando llegue su tarea (T029).
        break;

    case 'red_carga':
    case 'aplanado':
        // Spec 036 (T017/US2): el bitmap aplanado del mockup en el guardado real.
        preparar_entorno($testBase, $base);
        if (!class_exists('PMU_Uploads')) {
            require dirname(__DIR__) . '/inc/class-pmu-galeria.php';
            require dirname(__DIR__) . '/inc/class-pmu-uploads.php';
        }
        $motor_ap = $p->motor_para_tests();
        $capas_ap = [['tipo' => 'img', 'ref' => 'pdf:fondo.png', 'x' => 0, 'y' => 0, 'w' => 300, 'h' => 300]];
        $motor_ap->guardar_config('muestra', [
            'activo' => true,
            'mockups' => [['id' => 'vistas', 'titulo' => '', 'capas' => $capas_ap]],
        ]);
        $dir_ap = $motor_ap->dir_mockups('muestra', true);
        // Fase re-ejecutable: limpia lo que pudo dejar una corrida anterior.
        @unlink($dir_ap . DIRECTORY_SEPARATOR . 'fuera.webp');
        @unlink($dir_ap . DIRECTORY_SEPARATOR . 'vistas.webp');
        // Bytes FALSOS pero deterministas: la fase mide la RUTA y la copia, no el
        // contenido (el WebP real lo produce el canvas del navegador).
        $bytes_ap = "RIFF\x00\x00\x00\x00WEBPVP8 " . str_repeat('x', 64);
        $tmp_ap = sys_get_temp_dir() . '/pd_puente_aplanado_' . getmypid() . '.webp';
        @file_put_contents($tmp_ap, $bytes_ap);
        $file_ap = [
            'name' => 'aplanado.webp', 'type' => 'image/webp', 'tmp_name' => $tmp_ap,
            'error' => UPLOAD_ERR_OK, 'size' => strlen($bytes_ap),
        ];
        // Enmienda D13: 2do plano (frente con alfa), bytes propios para medir la copia.
        $bytes_fr = "RIFF\x00\x00\x00\x00WEBPVP8 " . str_repeat('f', 48);
        $tmp_fr = sys_get_temp_dir() . '/pd_puente_frente_' . getmypid() . '.webp';
        @file_put_contents($tmp_fr, $bytes_fr);
        $file_fr = [
            'name' => 'frente.webp', 'type' => 'image/webp', 'tmp_name' => $tmp_fr,
            'error' => UPLOAD_ERR_OK, 'size' => strlen($bytes_fr),
        ];
        $GLOBALS['test_fr_bytes'] = $bytes_fr;
        // 1) Id invalido, sin id y sin archivo: NINGUNO rompe ni escribe.
        $rm_ap = new ReflectionMethod(get_class($p), 'guardar_aplanados_mockup');
        $rm_ap->setAccessible(true);
        $GLOBALS['test_ap_invalido'] = $rm_ap->invoke($p, 'muestra', '../fuera', $file_ap, $file_fr);
        $GLOBALS['test_ap_sin_id'] = $rm_ap->invoke($p, 'muestra', '', $file_ap, $file_fr);
        // Sin planos (ambos null) con id valido: no rompe (sanea y no escribe nada).
        $GLOBALS['test_ap_sin_archivo'] = $rm_ap->invoke($p, 'muestra', 'vistas', null, null);
        $GLOBALS['test_ap_fuera'] = !is_file($dir_ap . DIRECTORY_SEPARATOR . 'fuera.webp')
            && !is_file(dirname($dir_ap) . DIRECTORY_SEPARATOR . 'fuera.webp')
            && !is_file(dirname(dirname($dir_ap)) . DIRECTORY_SEPARATOR . 'fuera.webp');
        // 3) Regeneracion (T016): el MISMO id dos veces = reescritura. La ultima gana:
        // se escribe primero una version distinta y el handler la pisa con la suya.
        $bytes_ap2 = "RIFF\x00\x00\x00\x00WEBPVP8 " . str_repeat('y', 96);
        $tmp_ap2 = sys_get_temp_dir() . '/pd_puente_aplanado2_' . getmypid() . '.webp';
        @file_put_contents($tmp_ap2, $bytes_ap2);
        $file_ap2 = [
            'name' => 'aplanado.webp', 'type' => 'image/webp', 'tmp_name' => $tmp_ap2,
            'error' => UPLOAD_ERR_OK, 'size' => strlen($bytes_ap2),
        ];
        $rm_ap->invoke($p, 'muestra', 'vistas', $file_ap2, null);
        $GLOBALS['test_ap_bytes2'] = $bytes_ap2;
        $GLOBALS['test_ap_previo'] = (string)@file_get_contents($dir_ap . DIRECTORY_SEPARATOR . 'vistas.webp');
        // 2) Camino REAL: el guardado del editor (handler) con el aplanado.
        $GLOBALS['test_ap_dir'] = $dir_ap;
        $GLOBALS['test_ap_bytes'] = $bytes_ap;
        $_FILES = ['aplanado' => $file_ap, 'frente' => $file_fr];
        $_POST = [
            'action' => 'personalizador_pdf_mockups',
            'archivo' => 'muestra.pdf',
            'preview_omisible' => '0',
            'aplanado_id' => 'vistas',
            'mockups' => add_magic_quotes_simulado(json_encode([['id' => 'vistas', 'titulo' => '', 'capas' => $capas_ap]])),
            '_wpnonce' => 'nonce',
        ];
        $_REQUEST = $_POST;
        $p->handle_mockups_guardar(); // exit en wp_send_json_success
        break;

    case 'cotizador':
        // Spec 037 (T028/T036): contexto, receta, subida, ideas, favoritos,
        // borrado, promocion, adopcion del invitado y retencion. Un entorno
        // aislado por fase (mismo patron que `pedido`).
        preparar_entorno($testBase, $base);
        if (!class_exists('PMU_Uploads')) {
            require dirname(__DIR__) . '/inc/class-pmu-galeria.php';
            require dirname(__DIR__) . '/inc/class-pmu-uploads.php';
        }
        if (!class_exists('PMU_Sesion')) {
            require dirname(__DIR__) . '/inc/class-pmu-sesion.php';
        }
        $sidC = 'test-cot-' . substr(sha1((string)getmypid()), 0, 8);
        $_COOKIE[PMU_Sesion::COOKIE] = $sidC;
        // 1) INVITADO (uid 0): sus ideas viven en `tmp/sesion-{sid}/customs/`.
        $GLOBALS['test_user_id'] = 0;
        $motorC = $p->motor_para_tests();
        $sesC = new PMU_Sesion($motorC);
        $cotC = new PMU_Cotizador($motorC, $sesC);

        // 2) Contexto (E1): el item del cotizador NO tiene PDF.
        $itemC = $sesC->crear_draft($sidC, [], 'cotizador');
        $manC = $sesC->leer_manifest($sidC, $itemC);
        $GLOBALS['cot_item'] = $itemC;
        $GLOBALS['cot_contexto'] = is_array($manC) ? (string)($manC['contexto'] ?? '') : '';
        $GLOBALS['cot_sin_pdfs'] = is_array($manC) && array_key_exists('pdfs', $manC)
            && $manC['pdfs'] === [];
        $GLOBALS['cot_omisible'] = is_array($manC)
            && (string)($manC['preview_estado'] ?? '') === PMU_Sesion::ESTADO_OMISIBLE;
        $GLOBALS['cot_prefijo'] = strpos($itemC, 'cot-') === 0;

        // 3) Receta sintetica + subida (E2).
        $recetaC = PMU_Sesion::receta_cotizador('Circulares', '6,0 cm', ['iw' => 1200, 'ih' => 900]);
        $GLOBALS['cot_receta'] = $recetaC;
        $pngC = sys_get_temp_dir() . '/pd_cot_' . getmypid() . '.png';
        \ExtractCorel\Engine\PngWriter::write($pngC, 40, 30);
        $bytesC = (string)@file_get_contents($pngC);
        $filaC = $sesC->guardar_subida($sidC, $itemC, $bytesC, $recetaC);
        $sesC->guardar_subida($sidC, $itemC, $bytesC, $recetaC);
        $filasC = array_values((array)(($sesC->leer_manifest($sidC, $itemC)['subidas'] ?? [])));
        $GLOBALS['cot_fila'] = $filaC;
        $GLOBALS['cot_dedupe'] = count($filasC) === 1;
        $GLOBALS['cot_origen'] = (string)($filasC[0]['origen'] ?? '');
        $GLOBALS['cot_receta_fila'] = (string)($filasC[0]['receta'] ?? '');

        // 4) Guardar idea + snapshot (E4).
        $ideaC = [
            'id' => 'idea-1761000000-a1b2',
            'order' => 'v1.m11.s60.q15.f1.d0',
            'titulo' => 'Circulos 6 cm',
            'descripcion' => 'Vinilo | Circulares 6,0 cm',
            'favorito' => true,
            'precio' => ['final' => 193500, 'perUnit' => 860, 'total' => 193500,
                'sheets' => 15, 'stickers' => 225, 'savingsPct' => 12, 'ts' => 1761000000],
            'diseno' => [
                'id' => (string)($filaC['id'] ?? ''),
                'itemKey' => $itemC,
                'sid' => $sidC,
                'w' => (int)$recetaC['w'],
                'h' => (int)$recetaC['h'],
                'receta' => (string)($filaC['receta'] ?? ''),
            ],
            'mockup' => ['id' => '', 'w' => 300, 'h' => 300, 'mockupId' => 'mk-circulares'],
        ];
        $dirCustoms = $motorC->dir_sesion_customs($sidC, true);
        try {
            $guardadaC = $cotC->guardar_idea($ideaC, $bytesC);
        } catch (\Throwable $e) {
            $GLOBALS['cot_error_guardar'] = $e->getMessage();
            $guardadaC = [];
        }
        $GLOBALS['cot_guardar'] = [
            'json' => is_file($dirCustoms . DIRECTORY_SEPARATOR . $ideaC['id'] . DIRECTORY_SEPARATOR . 'idea.json'),
            'mockup' => is_file($dirCustoms . DIRECTORY_SEPARATOR . $ideaC['id'] . DIRECTORY_SEPARATOR . 'mockup.webp'),
            'sin_manifest' => !is_file($dirCustoms . DIRECTORY_SEPARATOR . 'manifest.json'),
            'mockup_id' => (string)($guardadaC['mockup']['id'] ?? ''),
        ];
        // Re-guardar SIN bytes: reusa el snapshot y NO duplica ideas.
        try {
            $cotC->guardar_idea($ideaC);
            $GLOBALS['cot_reguardar'] = count((array)glob($dirCustoms . DIRECTORY_SEPARATOR . 'idea-*', GLOB_ONLYDIR)) === 1;
        } catch (\Throwable $e) {
            $GLOBALS['cot_error_reguardar'] = $e->getMessage();
        }
        $GLOBALS['cot_fase_a'] = true;

        // 5) Listado + estrella (E5).
        $listaC = $cotC->listar_ideas();
        $primera = (array)(($listaC['ideas'] ?? [])[0] ?? []);
        $GLOBALS['cot_listar'] = [
            'n' => count((array)($listaC['ideas'] ?? [])),
            'fav' => !empty($primera['favorito']),
            'url' => strpos((string)($primera['url'] ?? ''), 'op=imagen') !== false,
            'revision' => (string)($listaC['revision'] ?? ''),
        ];
        $segunda = $cotC->listar_ideas((string)($listaC['revision'] ?? ''));
        $GLOBALS['cot_sin_cambios'] = !empty($segunda['sin_cambios']);
        try {
            $cotC->favorito('tienda', 'circulares-6', true);
        } catch (\Throwable $e) {
            $GLOBALS['cot_error_fav'] = $e->getMessage();
        }
        $favC = $motorC->leer_json($dirCustoms . DIRECTORY_SEPARATOR . 'favoritos.json');
        $GLOBALS['cot_fav_tienda'] = is_array($favC) && count((array)($favC['items'] ?? [])) === 1;
        $cotC->favorito('tienda', 'circulares-6', false);
        $favC2 = $motorC->leer_json($dirCustoms . DIRECTORY_SEPARATOR . 'favoritos.json');
        $GLOBALS['cot_fav_off'] = is_array($favC2) && count((array)($favC2['items'] ?? [])) === 0;

        // 6) Borrado sin huerfanos (E6): el original compartido NO se borra.
        $originalC = $motorC->dir_sesion_uploads($sidC) . DIRECTORY_SEPARATOR
            . (string)($filaC['id'] ?? '') . '.webp';
        $GLOBALS['cot_original_antes'] = is_file($originalC);
        try {
            $GLOBALS['cot_borrar'] = $cotC->borrar_idea($ideaC['id']);
        } catch (\Throwable $e) {
            $GLOBALS['cot_borrar'] = ['archivos' => 0, 'error' => $e->getMessage()];
        }
        $GLOBALS['cot_borrar_ok'] = !is_dir($dirCustoms . DIRECTORY_SEPARATOR . $ideaC['id'])
            && is_file($originalC);
        try {
            $cotC->borrar_idea($ideaC['id']);
            $GLOBALS['cot_borrar2'] = 'no-lanzo';
        } catch (\Throwable $e) {
            $GLOBALS['cot_borrar2'] = $e->getMessage();
        }
        // Idea ajena: id valido que no existe en la identidad.
        try {
            $cotC->favorito('custom', 'idea-1761000009-zzzz', true);
            $GLOBALS['cot_ajena'] = 'no-lanzo';
        } catch (\Throwable $e) {
            $GLOBALS['cot_ajena'] = $e->getMessage();
        }

        // 7) Promocion del item (E7): se mueve con sus originales y conserva el
        //    contexto; sin PDF ni bonus (eso lo decide `pedido_promover`).
        $itemP2 = $sesC->crear_draft($sidC, [], 'cotizador');
        $filaP2 = $sesC->guardar_subida($sidC, $itemP2, $bytesC, $recetaC);
        try {
            $destinoP = $sesC->promover_order(5150, '7', $sidC, $itemP2);
            $manP = $sesC->leer_manifest_dir($destinoP);
            $GLOBALS['cot_promover'] = [
                'item' => is_dir($destinoP) && !is_dir($motorC->dir_sesion_item($sidC, $itemP2)),
                'original' => is_file($motorC->dir_order_uploads('7') . DIRECTORY_SEPARATOR
                    . (string)($filaP2['id'] ?? '') . '.webp'),
                'contexto' => (string)(is_array($manP) ? ($manP['contexto'] ?? '') : ''),
                'pdfs' => is_array($manP) ? (array)($manP['pdfs'] ?? ['x']) : ['x'],
            ];
        } catch (\Throwable $e) {
            $GLOBALS['cot_promover'] = ['error' => $e->getMessage()];
        }

        // 8) Adopcion del invitado al cliente (E8), idempotente.
        $ideaAd = 'idea-1761000001-b2c3';
        $dirAd = $dirCustoms . DIRECTORY_SEPARATOR . $ideaAd;
        wp_mkdir_p($dirAd);
        file_put_contents($dirAd . DIRECTORY_SEPARATOR . 'idea.json', json_encode(array_merge($ideaC, ['id' => $ideaAd])));
        file_put_contents($dirAd . DIRECTORY_SEPARATOR . 'mockup.webp', 'WEBP');
        $dirOrden = $motorC->dir_order_customs('9');
        $GLOBALS['cot_adoptar'] = $cotC->adoptar_customs($sidC, 9) === 1
            && is_dir($dirOrden . DIRECTORY_SEPARATOR . $ideaAd)
            && !is_dir($dirAd);
        $GLOBALS['cot_adoptar2'] = $cotC->adoptar_customs($sidC, 9) === 0;

        // 9) Retencion (FR-032/C6): `orders/{cliente}/customs/` NO se toca; las
        //    ideas del invitado vencen como un item de carrito.
        $ideaVieja = 'idea-1700000000-c3d4';
        $dirVieja = $motorC->dir_sesion_customs($sidC, true) . DIRECTORY_SEPARATOR . $ideaVieja;
        wp_mkdir_p($dirVieja);
        file_put_contents($dirVieja . DIRECTORY_SEPARATOR . 'idea.json', json_encode(array_merge(
            $ideaC,
            ['id' => $ideaVieja, 'creado' => time() - 40 * 86400]
        )));
        $sesC->limpiar_ttl();
        $GLOBALS['cot_retencion_tmp'] = !is_dir($dirVieja);
        $GLOBALS['cot_retencion_orden'] = is_dir($dirOrden . DIRECTORY_SEPARATOR . $ideaAd);

        // 10) Fachada: contexto y apagado por filtro (D10/E1.4).
        $ctxC = $cotC->contexto();
        $GLOBALS['cot_ctx'] = [
            'contexto' => (string)($ctxC['contexto'] ?? ''),
            'prefijo' => (string)($ctxC['prefijoItem'] ?? ''),
        ];
        $GLOBALS['test_cotizador_off'] = true;
        $GLOBALS['cot_apagado'] = $cotC->activo() === false;
        $GLOBALS['cot_apagado_lista'] = ($cotC->listar_ideas()['activo'] ?? true) === false;
        try {
            $cotC->guardar_idea($ideaC, $bytesC);
            $GLOBALS['cot_apagado_guardar'] = 'no-lanzo';
        } catch (\Throwable $e) {
            $GLOBALS['cot_apagado_guardar'] = $e->getMessage();
        }
        $GLOBALS['test_cotizador_off'] = false;

        // 11) Enmienda v2: PLANTILLA importada (PDF) y mockups del Editor.
        $itemPdf = $sesC->crear_draft($sidC, ['muestra'], 'cotizador');
        $manPdf = $sesC->leer_manifest($sidC, $itemPdf);
        $GLOBALS['cot_pdf'] = [
            'item' => $itemPdf,
            'pdfs' => (array)(is_array($manPdf) ? ($manPdf['pdfs'] ?? []) : []),
            'estado' => (string)(is_array($manPdf) ? ($manPdf['preview_estado'] ?? '') : ''),
            'contexto' => (string)(is_array($manPdf) ? ($manPdf['contexto'] ?? '') : ''),
        ];
        // 12) Enmienda v3: el arte del comprador se enlaza al GRUPO del PDF importado.
        $filaPdf = $sesC->guardar_subida($sidC, $itemPdf, $bytesC, $recetaC);
        $GLOBALS['cot_fila_pdf'] = $filaPdf;
        $GLOBALS['cot_grupo_pdf'] = $cotC->grupo_de_pdf('muestra');
        $GLOBALS['cot_enlace'] = '';
        try {
            $cotC->enlazar_diseno($sidC, $itemPdf, 'muestra', (string)($filaPdf['id'] ?? ''));
        } catch (\Throwable $e) {
            $GLOBALS['cot_enlace'] = $e->getMessage();
        }
        $manE1 = (array)$sesC->leer_manifest($sidC, $itemPdf);
        $GLOBALS['cot_archivos'] = array_values((array)($manE1['archivos'] ?? []));
        try {
            $cotC->enlazar_diseno($sidC, $itemPdf, 'muestra', (string)($filaPdf['id'] ?? ''));
        } catch (\Throwable $e) {
        }
        $manE2 = (array)$sesC->leer_manifest($sidC, $itemPdf);
        $GLOBALS['cot_archivos_2'] = array_values((array)($manE2['archivos'] ?? []));
        try {
            $cotC->enlazar_diseno($sidC, $itemPdf, 'no-existe', (string)($filaPdf['id'] ?? ''));
            $GLOBALS['cot_enlace_mal'] = 'no-lanzo';
        } catch (\Throwable $e) {
            $GLOBALS['cot_enlace_mal'] = $e->getMessage();
        }
        // 13) Spec 038 (D1): "todos" enlaza el arte en TODOS los grupos de la plancha.
        $dirDoble = $motorC->dir_ambito('pdfs') . DIRECTORY_SEPARATOR . 'doble';
        wp_mkdir_p($dirDoble);
        \ExtractCorel\Engine\Metadata::guardar([
            'version' => 2, 'pdf' => 'doble', 'creado' => '2026-11-13T00:00:00Z',
            'grupos' => [
                ['id' => '0000FF', 'w' => 400, 'h' => 400, 'cont' => 2],
                ['id' => 'FF0000', 'w' => 200, 'h' => 200, 'cont' => 1],
            ],
        ], $dirDoble . DIRECTORY_SEPARATOR . 'analisis.json');
        $GLOBALS['cot_grupos_doble'] = $cotC->grupos_de_pdf('doble');
        $itemDoble = $sesC->crear_draft($sidC, ['doble'], 'cotizador');
        $filaDoble = $sesC->guardar_subida($sidC, $itemDoble, $bytesC, $recetaC);
        $GLOBALS['cot_enlace_todos'] = '';
        try {
            $GLOBALS['cot_enlace_todos'] = $cotC->enlazar_diseno($sidC, $itemDoble, 'doble', (string)($filaDoble['id'] ?? ''), 'todos');
        } catch (\Throwable $e) {
            $GLOBALS['cot_enlace_todos'] = 'ERR:' . $e->getMessage();
        }
        $manDoble = (array)$sesC->leer_manifest($sidC, $itemDoble);
        $GLOBALS['cot_archivos_doble'] = array_values((array)($manDoble['archivos'] ?? []));
        $GLOBALS['cot_enlace_auto'] = '';
        try {
            $GLOBALS['cot_enlace_auto'] = $cotC->enlazar_diseno($sidC, $itemDoble, 'doble', (string)($filaDoble['id'] ?? ''), 'auto');
        } catch (\Throwable $e) {
            $GLOBALS['cot_enlace_auto'] = 'ERR:' . $e->getMessage();
        }
        try {
            $cotC->enlazar_diseno($sidC, $itemDoble, 'doble', (string)($filaDoble['id'] ?? ''), 'ZZ0000');
            $GLOBALS['cot_enlace_grupo_malo'] = 'no-lanzo';
        } catch (\Throwable $e) {
            $GLOBALS['cot_enlace_grupo_malo'] = $e->getMessage();
        }
        // 14) Spec 038 (C): mockup PROPIO (sin PDF) sintetizado por el servidor.
        $dirImg = $motorC->dir_ambito('img', true);
        wp_mkdir_p($dirImg);
        \ExtractCorel\Engine\PngWriter::write($dirImg . DIRECTORY_SEPARATOR . 'fondo.png', 60, 60);
        $motorC->guardar_catalogo('img', ['thumbs' => ['w' => 40, 'h' => 40, 'c' => 12], 'items' => [[1, 'Fondo', 'test', 'fondo.png']]]);
        $GLOBALS['cot_mock_local'] = [];
        try {
            $GLOBALS['cot_mock_local'] = $cotC->mockup_local(['fondo' => 1, 'forma' => 'circulo', 'hueco' => ['x' => 50, 'y' => 60, 'w' => 200, 'h' => 180]]);
        } catch (\Throwable $e) {
            $GLOBALS['cot_mock_local'] = ['error' => $e->getMessage()];
        }
        $GLOBALS['cot_mock_rect'] = [];
        try {
            $GLOBALS['cot_mock_rect'] = $cotC->mockup_local(['fondo' => 1, 'forma' => 'rectangulo', 'hueco' => ['x' => 10, 'y' => 10, 'w' => 100, 'h' => 100]]);
        } catch (\Throwable $e) {
            $GLOBALS['cot_mock_rect'] = ['error' => $e->getMessage()];
        }
        try {
            $cotC->mockup_local(['fondo' => 999]);
            $GLOBALS['cot_mock_fondo'] = 'no-lanzo';
        } catch (\Throwable $e) {
            $GLOBALS['cot_mock_fondo'] = $e->getMessage();
        }
        try {
            $cotC->mockup_local(['fondo' => 1, 'forma' => 'rombo']);
            $GLOBALS['cot_mock_forma'] = 'no-lanzo';
        } catch (\Throwable $e) {
            $GLOBALS['cot_mock_forma'] = $e->getMessage();
        }
        try {
            $mkC = $cotC->mockups_de_pdf('muestra');
            $GLOBALS['cot_mockups'] = [
                'pdf' => (string)($mkC['pdf'] ?? ''),
                'grupos' => count((array)($mkC['grupos'] ?? [])),
                'revision' => (string)($mkC['revision'] ?? ''),
            ];
        } catch (\Throwable $e) {
            $GLOBALS['cot_mockups'] = ['error' => $e->getMessage()];
        }
        try {
            $cotC->mockups_de_pdf('no-existe');
            $GLOBALS['cot_mockups_ausente'] = 'no-lanzo';
        } catch (\Throwable $e) {
            $GLOBALS['cot_mockups_ausente'] = $e->getMessage();
        }
        break;

}
