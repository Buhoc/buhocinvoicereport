<?php
/**
 * Copia de la plantilla publicaciones/herramientas/comun/BuhocKeyring.php para Buhoc Invoice Report.
 *
 * Llavero común de los módulos Buhoc con IA: reutiliza la clave de API de otro módulo Buhoc
 * de la misma tienda, para no pedirla dos veces.
 *
 * Plantilla: cada módulo la copia en su carpeta de clases con su propio nombre de clase
 * (por ejemplo BuhocPosKeyring) para que dos módulos instalados no declaren la misma clase,
 * y pone en SELF su nombre técnico. Escrita para PHP 7.2 o superior.
 *
 * Regla: la clave propia del módulo manda. Si no tiene, se usa la del mismo proveedor de otro
 * módulo Buhoc activo, en el orden de SOURCES. Cada módulo cuenta su propio gasto.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class BuhocInvoiceReportKeyring
{
    /** Nombre técnico del módulo que usa esta copia: su clave no cuenta como compartida. */
    const SELF = 'buhocinvoicereport';

    /** Comienzo de las claves cifradas con seal(); el número es la versión del formato. */
    const ENCRYPTED = 'bhk1:';

    /** Módulos Buhoc con IA y dónde guarda cada uno su clave. */
    const SOURCES = [
        'buhocaiassistant' => ['name' => 'Asistente de compras con IA', 'anthropic' => 'BUHOCAIASSISTANT_API_KEY', 'openai' => 'BUHOCAIASSISTANT_OPENAI_KEY'],
        'buhocaiseo' => ['name' => 'SEO con IA', 'anthropic' => 'BUHOCAISEO_API_KEY', 'openai' => 'BUHOCAISEO_OPENAI_KEY'],
        'buhocaitranslate' => ['name' => 'Traductor con IA', 'anthropic' => 'BUHOCAITRANSLATE_API_KEY', 'openai' => 'BUHOCAITRANSLATE_OPENAI_KEY'],
        'bhrecompensas' => ['name' => 'Socios y Distribuidores', 'anthropic' => 'BHREC_AI_ANTHROPIC_KEY', 'openai' => 'BHREC_AI_OPENAI_KEY'],
        'onepagecheckout' => ['name' => 'One Page Checkout', 'anthropic' => 'BUHOC_OPC_AI_API_KEY', 'openai' => 'BUHOC_OPC_AI_OPENAI_KEY'],
        'buhocstock' => ['name' => 'Gestión de Stock Avanzada', 'anthropic' => 'BS_AI_ANTHROPIC_KEY', 'openai' => 'BS_AI_OPENAI_KEY', 'encrypted' => true],
        'buhocpos' => ['name' => 'TPV', 'anthropic' => 'BUHOCPOS_AI_KEY'],
        'buhocinvoicereport' => ['name' => 'Informe de facturas para la gestoría', 'anthropic' => 'BUHOCINVREP_AI_KEY', 'openai' => 'BUHOCINVREP_AI_OPENAI_KEY'],
    ];

    /**
     * Clave que debe usar el módulo: la propia o, si está vacía, la de otro módulo Buhoc.
     *
     * @param string $provider 'anthropic' u 'openai'
     * @param string $own clave propia del módulo ('' si no tiene)
     *
     * @return array{key: string, module: string, name: string} module y name vacíos si es la propia
     */
    public static function resolve($provider, $idShop, $own)
    {
        $own = trim((string) $own);
        if ($own !== '') {
            return ['key' => $own, 'module' => '', 'name' => ''];
        }
        return static::shared($provider, $idShop);
    }

    /** Primera clave válida del proveedor en otro módulo Buhoc activo de la tienda. */
    public static function shared($provider, $idShop)
    {
        $none = ['key' => '', 'module' => '', 'name' => ''];
        if ($provider !== 'anthropic' && $provider !== 'openai') {
            return $none;
        }
        foreach (self::SOURCES as $module => $source) {
            if ($module === static::SELF || empty($source[$provider]) || !Module::isEnabled($module)) {
                continue;
            }
            $value = trim((string) Configuration::get($source[$provider], null, null, (int) $idShop));
            if (self::isEncrypted($value)) {
                $value = self::open($value, $provider);
            } elseif ($value !== '' && !empty($source['encrypted'])) {
                $value = self::decrypt($value, (int) $idShop, $provider);
            }
            if (self::looksValid($provider, $value)) {
                return ['key' => $value, 'module' => $module, 'name' => $source['name']];
            }
        }
        return $none;
    }

    /** Evita usar una clave de OpenAI como de Claude o un valor que no es una clave. */
    public static function looksValid($provider, $key)
    {
        if (!is_string($key) || strlen($key) < 20 || strlen($key) > 512 || preg_match('/\s/', $key)) {
            return false;
        }
        $isAnthropic = strpos($key, 'sk-ant-') === 0;
        return $provider === 'anthropic' ? $isAnthropic : (!$isAnthropic && strpos($key, 'sk-') === 0);
    }

    /** Clave para mostrar: los 7 primeros y los 4 últimos caracteres. */
    public static function mask($key)
    {
        $key = (string) $key;
        return $key === '' ? '' : substr($key, 0, 7) . '…' . substr($key, -4);
    }

    /** Una clave guardada con seal(). */
    public static function isEncrypted($value)
    {
        return strpos((string) $value, self::ENCRYPTED) === 0;
    }

    /** El servidor puede cifrar (OpenSSL con AES-256-GCM). */
    public static function canEncrypt()
    {
        return function_exists('openssl_encrypt') && in_array('aes-256-gcm', array_map('strtolower', openssl_get_cipher_methods()), true);
    }

    /**
     * Cifra una clave para guardarla (AES-256-GCM). La clave de cifrado sale de _COOKIE_KEY_, que
     * está en los archivos de la tienda y no en la base de datos. El proveedor va autenticado, así
     * que una clave cifrada de Claude no se puede hacer pasar por una de OpenAI.
     *
     * @return string '' si no se puede cifrar
     */
    public static function seal($key, $provider)
    {
        $key = trim((string) $key);
        if ($key === '' || !self::canEncrypt()) {
            return '';
        }
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($key, 'aes-256-gcm', self::secret(), OPENSSL_RAW_DATA, $iv, $tag, 'buhoc:' . $provider);

        return $cipher === false ? '' : self::ENCRYPTED . base64_encode($iv . $tag . $cipher);
    }

    /** Descifra lo que guarda seal(); '' si no se puede (otra _COOKIE_KEY_, valor cambiado). */
    public static function open($value, $provider)
    {
        if (!self::isEncrypted($value) || !self::canEncrypt()) {
            return '';
        }
        $bytes = base64_decode(substr((string) $value, strlen(self::ENCRYPTED)), true);
        if ($bytes === false || strlen($bytes) < 29) {
            return '';
        }
        $key = openssl_decrypt(substr($bytes, 28), 'aes-256-gcm', self::secret(), OPENSSL_RAW_DATA, substr($bytes, 0, 12), substr($bytes, 12, 16), 'buhoc:' . $provider);

        return $key === false ? '' : $key;
    }

    private static function secret()
    {
        return hash_hmac('sha256', 'buhoc-ai-key', _COOKIE_KEY_, true);
    }

    /** Descifra las claves que guarda Gestión de Stock Avanzada (AES-256-GCM con la clave de la instalación). */
    private static function decrypt($encoded, $idShop, $provider)
    {
        if (!function_exists('openssl_decrypt')) {
            return '';
        }
        $bytes = base64_decode($encoded, true);
        if ($bytes === false || strlen($bytes) < 29) {
            return '';
        }
        $secret = openssl_decrypt(substr($bytes, 28), 'aes-256-gcm', hash('sha256', _COOKIE_KEY_, true), OPENSSL_RAW_DATA, substr($bytes, 0, 12), substr($bytes, 12, 16), $idShop . ':' . $provider);
        return $secret === false ? '' : $secret;
    }
}
