<?php
namespace Opencart\Catalog\Controller\Extension\WebpixOptimizer\Module;

class WebpixOptimizer extends \Opencart\System\Engine\Controller {
    const DEFAULT_CDN_HOST = 'https://cdn.webpix.io';
    const SUPPORTED_IMAGE_EXTENSIONS = array('jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp', 'ico', 'svg');
    const MIN_RESPONSIVE_WIDTH = 500;

    private $cache = array();

    public function rewrite(&$route, &$data, &$output) {
        if (!is_string($output) || $output === '') {
            return;
        }

        if (!$this->isConfigured()) {
            return;
        }

        if ($this->getBool('optimize_fonts') && stripos($output, 'fonts.googleapis.com') !== false) {
            $output = $this->rewriteGoogleFonts($output);
        }
        if ($this->getBool('optimize_css') && stripos($output, '<link') !== false) {
            $output = $this->rewriteStylesheets($output);
        }
        if ($this->getBool('optimize_js') && stripos($output, '<script') !== false) {
            $output = $this->rewriteScripts($output);
        }
        if (($this->getBool('optimize_images') || $this->getBool('optimize_svg')) && stripos($output, '<img') !== false) {
            $output = $this->rewriteImages($output);
            $output = $this->rewriteSrcsets($output);
        }
        if ($this->getBool('auto_dimensions') && stripos($output, 'id="logo"') !== false && stripos($output, '<img') !== false) {
            $output = $this->addLogoDimensions($output);
        }
        if (($this->getBool('optimize_images') || $this->getBool('optimize_svg')) && strpos($output, 'url(') !== false) {
            $output = $this->rewriteCssUrls($output);
        }
        if ($this->getBool('listing_lcp') && $this->getBool('optimize_images') && stripos($output, '<img') !== false) {
            $output = $this->optimizeListingLcpImage($output);
        }
    }

    private function rewriteStylesheets($html) {
        return preg_replace_callback('/<link\b(?=[^>]*\brel=["\'][^"\']*stylesheet[^"\']*["\'])[^>]*\bhref=["\']([^"\']+)["\'][^>]*>/i', function ($matches) {
            return str_replace($matches[1], $this->buildAssetUrl($matches[1], 'css'), $matches[0]);
        }, $html);
    }

    private function rewriteScripts($html) {
        return preg_replace_callback('/<script\b[^>]*\bsrc=["\']([^"\']+)["\'][^>]*><\/script>/i', function ($matches) {
            return str_replace($matches[1], $this->buildAssetUrl($matches[1], 'js'), $matches[0]);
        }, $html);
    }

    private function rewriteImages($html) {
        return preg_replace_callback('/<img\b[^>]*>/i', function ($matches) {
            $tag = $matches[0];
            $originalSrc = $this->extractAttribute($tag, 'src');
            $dimensions = $this->extractDimensions($tag, $originalSrc);

            $tag = preg_replace_callback('/(\s+src=["\'])([^"\']+)(["\'])/i', function ($srcMatches) use ($dimensions) {
                return $srcMatches[1] . $this->buildImageUrl($srcMatches[2], $dimensions['width'], $dimensions['height']) . $srcMatches[3];
            }, $tag, 1);

            if ($this->getBool('auto_dimensions')) {
                $tag = $this->addMissingImageDimensions($tag, $dimensions);
            }

            if ($this->getBool('responsive_srcset') && stripos($tag, 'srcset=') === false) {
                $tag = $this->addResponsiveSrcset($tag, $dimensions, $originalSrc);
            }

            return $tag;
        }, $html);
    }

    private function rewriteSrcsets($html) {
        return preg_replace_callback('/\s(srcset)=["\']([^"\']+)["\']/i', function ($matches) {
            $parts = explode(',', $matches[2]);
            $rewritten = array();

            foreach ($parts as $part) {
                $part = trim($part);
                if ($part === '') {
                    continue;
                }

                $subParts = preg_split('/\s+/', $part, 2);
                $url = isset($subParts[0]) ? $subParts[0] : '';
                $descriptor = isset($subParts[1]) ? trim($subParts[1]) : '';
                $width = 0;

                if ($descriptor !== '' && preg_match('/^([0-9]+)w$/i', $descriptor, $widthMatch)) {
                    $width = (int)$widthMatch[1];
                }

                $rewritten[] = trim(str_replace(',', '%2C', $this->buildImageUrl($url, $width, 0)) . ' ' . $descriptor);
            }

            return ' srcset="' . htmlspecialchars(implode(', ', $rewritten), ENT_QUOTES, 'UTF-8') . '"';
        }, $html);
    }

    private function addResponsiveSrcset($tag, $dimensions, $src) {
        if ($src === '') {
            return $tag;
        }

        $origin = $this->extractOrigin($src);
        if ($origin === null || $origin['extension'] === 'svg') {
            return $tag;
        }

        $width = (int)$dimensions['width'];
        $height = (int)$dimensions['height'];
        if (!$this->isResponsiveImageCandidate($tag, $origin['path'], $width, $height)) {
            return $tag;
        }

        $srcset = array();
        foreach ($this->getResponsiveWidths($width) as $targetWidth) {
            $targetHeight = $this->scaleHeight($targetWidth, $width, $height);
            $srcset[] = str_replace(',', '%2C', $this->buildImageUrl($src, $targetWidth, $targetHeight)) . ' ' . $targetWidth . 'w';
        }

        if (!$srcset) {
            return $tag;
        }

        $attributes = ' srcset="' . htmlspecialchars(implode(', ', $srcset), ENT_QUOTES, 'UTF-8') . '"';
        if (stripos($tag, ' sizes=') === false) {
            $sizes = $width > 0 ? '(max-width: ' . $width . 'px) 100vw, ' . $width . 'px' : '100vw';
            $attributes .= ' sizes="' . htmlspecialchars($sizes, ENT_QUOTES, 'UTF-8') . '"';
        }

        return preg_replace('/\s*\/?>$/', $attributes . '$0', $tag, 1);
    }

    private function addMissingImageDimensions($tag, $dimensions) {
        $width = (int)$dimensions['width'];
        $height = (int)$dimensions['height'];

        if ($width <= 0 || $height <= 0) {
            return $tag;
        }

        $attributes = '';
        if (stripos($tag, ' width=') === false) {
            $attributes .= ' width="' . $width . '"';
        }

        if (stripos($tag, ' height=') === false) {
            $attributes .= ' height="' . $height . '"';
        }

        if ($attributes === '') {
            return $tag;
        }

        return preg_replace('/\s*\/?>$/', $attributes . '$0', $tag, 1);
    }

    private function addLogoDimensions($html) {
        $logoDimensions = $this->getConfiguredLogoDimensions();
        if ($logoDimensions['width'] <= 0 || $logoDimensions['height'] <= 0) {
            return $html;
        }

        return preg_replace_callback('/(<div\b[^>]*\bid=["\']logo["\'][^>]*>.*?<img\b[^>]*>)/is', function ($matches) use ($logoDimensions) {
            return preg_replace_callback('/<img\b[^>]*>/i', function ($imgMatches) use ($logoDimensions) {
                return $this->addMissingImageDimensions($imgMatches[0], $logoDimensions);
            }, $matches[1], 1);
        }, $html);
    }

    private function getConfiguredLogoDimensions() {
        $logo = trim((string)$this->config->get('config_logo'));
        if ($logo === '' || !defined('DIR_IMAGE')) {
            return array('width' => 0, 'height' => 0);
        }

        $path = rtrim(DIR_IMAGE, '/\\') . DIRECTORY_SEPARATOR . str_replace(array('/', '\\'), DIRECTORY_SEPARATOR, ltrim($logo, '/\\'));
        if (!is_file($path)) {
            return array('width' => 0, 'height' => 0);
        }

        $size = @getimagesize($path);
        if (!is_array($size) || empty($size[0]) || empty($size[1])) {
            return array('width' => 0, 'height' => 0);
        }

        return array('width' => (int)$size[0], 'height' => (int)$size[1]);
    }

    private function rewriteCssUrls($html) {
        return preg_replace_callback('/url\([\'"]?([^\'")]+)[\'"]?\)/i', function ($matches) {
            return $this->isSupportedImageUrl($matches[1])
                ? str_replace($matches[1], $this->buildImageUrl($matches[1]), $matches[0])
                : $matches[0];
        }, $html);
    }

    private function optimizeListingLcpImage($html) {
        $optimized = 0;
        return preg_replace_callback('/<img\b[^>]*>/i', function ($matches) use (&$optimized) {
            $tag = $matches[0];
            $origin = $this->extractOrigin($this->extractAttribute($tag, 'src'));
            if ($origin === null || $origin['extension'] === 'svg') {
                return $tag;
            }

            if (!$this->isLcpCandidateImage($tag, $origin['path'])) {
                return $tag;
            }

            $tag = preg_replace('/\sloading=["\']lazy["\']/i', '', $tag);
            if (stripos($tag, 'fetchpriority=') !== false) {
                $tag = preg_replace('/\sfetchpriority=["\'][^"\']*["\']/i', ' fetchpriority="high"', $tag, 1);
            } else {
                $tag = preg_replace('/<img\b/i', '<img fetchpriority="high"', $tag, 1);
            }
            if (stripos($tag, 'decoding=') !== false) {
                $tag = preg_replace('/\sdecoding=["\'][^"\']*["\']/i', ' decoding="sync"', $tag, 1);
            } else {
                $tag = preg_replace('/<img\b/i', '<img decoding="sync"', $tag, 1);
            }
            $optimized++;
            return $tag;
        }, $html, 6);
    }

    private function isLcpCandidateImage($tag, $path) {
        $haystack = strtolower($tag . ' ' . $path);

        foreach (array('logo', 'icon', 'avatar', 'badge', 'sprite', 'emoji') as $needle) {
            if (strpos($haystack, $needle) !== false) {
                return false;
            }
        }

        if (strpos($haystack, 'img-thumbnail') !== false || strpos($haystack, 'product') !== false || strpos($haystack, '/catalog/') !== false) {
            return true;
        }

        $dimensions = $this->extractDimensions($tag, $this->extractAttribute($tag, 'src'));
        return (int)$dimensions['width'] >= self::MIN_RESPONSIVE_WIDTH;
    }

    private function rewriteGoogleFonts($html) {
        $html = preg_replace_callback('/<link\b[^>]*\bhref=["\']([^"\']*fonts\.googleapis\.com[^"\']*)["\'][^>]*>/i', function ($matches) {
            $updated = $this->rewriteGoogleFontsUrl(trim($matches[1]));
            return $updated === $matches[1] ? $matches[0] : str_replace($matches[1], $updated, $matches[0]);
        }, $html);

        $html = preg_replace_callback('/(@import\s+url\(\s*[\"\']?)((?:https?:)?\/\/fonts\.googleapis\.com\/[^\"\')\s]+)([\"\']?\s*\))/i', function ($matches) {
            return $matches[1] . $this->rewriteGoogleFontsUrl(trim($matches[2])) . $matches[3];
        }, $html);

        return preg_replace_callback('/(@import\s+[\"\'])((?:https?:)?\/\/fonts\.googleapis\.com\/[^\"\')\s]+)([\"\'])/i', function ($matches) {
            return $matches[1] . $this->rewriteGoogleFontsUrl(trim($matches[2])) . $matches[3];
        }, $html);
    }

    private function rewriteGoogleFontsUrl($url) {
        $decoded = html_entity_decode($url, ENT_QUOTES, 'UTF-8');
        $schemeLess = strpos($decoded, '//') === 0;
        $candidate = $schemeLess ? 'https:' . $decoded : $decoded;
        $parts = parse_url($candidate);
        if (!$parts || empty($parts['host']) || strcasecmp($parts['host'], 'fonts.googleapis.com') !== 0) {
            return $url;
        }
        $query = isset($parts['query']) ? $parts['query'] : '';
        if (!$this->getBool('force_font_display') && preg_match('/(?:^|&)display=[^&]*/i', $query)) {
            return $url;
        }
        $query = trim((string)preg_replace('/(?:^|&)display=[^&]*/i', '', $query), '&');
        $parts['query'] = $query !== '' ? $query . '&display=' . rawurlencode($this->getString('font_display', 'swap')) : 'display=' . rawurlencode($this->getString('font_display', 'swap'));
        $updated = $this->buildUrlFromParts($parts);
        if ($schemeLess) {
            $updated = preg_replace('#^https:#i', '', $updated);
        }
        return strpos($url, '&amp;') !== false ? str_replace('&', '&amp;', $updated) : $updated;
    }

    private function buildImageUrl($url, $width = 0, $height = 0) {
        $key = 'img|' . $url . '|w=' . (int)$width . '|h=' . (int)$height;
        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }

        $origin = $this->extractOrigin($url);
        if ($origin === null || $this->isWebpixUrl($url)) {
            return $this->cache[$key] = $url;
        }

        if ($origin['extension'] === 'svg') {
            return $this->cache[$key] = $this->getBool('optimize_svg') ? $this->buildSvgUrl($origin['host'], $origin['path']) : $url;
        }

        if (!$this->getBool('optimize_images')) {
            return $this->cache[$key] = $url;
        }

        $quality = max(1, min(100, (int)$this->getString('quality', '75')));
        $format = $this->getString('format', 'webp');
        $resizeMode = $this->getString('resize_mode', 'default');
        if ($resizeMode === 'default') {
            $resizeMode = 'fit';
            $height = 0;
        }

        $kid = $this->getString('cloud_name');
        $source = $origin['host'] . '/' . ltrim($origin['path'], '/');
        $sourcePath = $this->buildImageSourcePath($source, (int)$width, (int)$height, $quality, $format, $resizeMode);

        if ($this->getBool('secure_images')) {
            $token = $this->encryptToken('/img/' . $sourcePath, 'img', '/img/');
            if ($token !== '') {
                return $this->cache[$key] = $this->getCdnHost() . '/img/k_' . rawurlencode($kid) . '/e1_' . $token;
            }
        }

        $payload = sprintf('v=1|t=img|k=%s|w=%d|h=%d|q=%d|f=%s|rs=%s|%s', $kid, (int)$width, (int)$height, $quality, $format, $resizeMode, $source);
        return $this->cache[$key] = $this->getCdnHost() . '/img/k_' . rawurlencode($kid) . '/s1_' . $this->signPayload($payload) . '/' . $sourcePath;
    }

    private function buildSvgUrl($host, $path) {
        $kid = $this->getString('cloud_name');
        $source = trim($host) . '/' . ltrim(trim($path), '/');
        if ($this->getBool('secure_images')) {
            $token = $this->encryptToken('/svg/' . $source, 'svg', '/svg/');
            if ($token !== '') {
                return $this->getCdnHost() . '/svg/k_' . rawurlencode($kid) . '/e1_' . $token;
            }
        }
        $payload = sprintf('v=1|t=svg|k=%s|%s', $kid, $source);
        return $this->getCdnHost() . '/svg/k_' . rawurlencode($kid) . '/s1_' . $this->signPayload($payload) . '/' . $source;
    }

    private function buildAssetUrl($url, $type) {
        $key = $type . '|' . $url;
        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }
        if ($this->isWebpixUrl($url)) {
            return $this->cache[$key] = $url;
        }
        $origin = $this->extractOrigin($url);
        if ($origin === null) {
            return $this->cache[$key] = $url;
        }
        $kid = $this->getString('cloud_name');
        $mode = 'proxy';
        $source = $origin['host'] . '/' . ltrim($origin['path'], '/');
        $query = $origin['query'];
        $secureOption = $type === 'css' ? 'secure_css' : 'secure_js';
        if ($this->getBool($secureOption)) {
            $token = $this->encryptToken('/' . $type . '/a_' . $mode . '/' . $source, $type, '/' . $type . '/', $query);
            if ($token !== '') {
                return $this->cache[$key] = $this->getCdnHost() . '/' . $type . '/k_' . rawurlencode($kid) . '/e1_' . $token;
            }
        }
        $payload = sprintf('v=1|t=%s|k=%s|a=%s|sq=%s|%s', $type, $kid, $mode, $query !== '' ? $query : '-', $source);
        $result = $this->getCdnHost() . '/' . $type . '/k_' . rawurlencode($kid) . '/s1_' . $this->signPayload($payload) . '/a_' . $mode . '/' . $source;
        return $this->cache[$key] = $query !== '' ? $result . '?' . $query : $result;
    }

    private function extractOrigin($url) {
        $url = html_entity_decode(trim($url), ENT_QUOTES, 'UTF-8');
        if ($url === '' || preg_match('#^(data:|blob:|mailto:|tel:|javascript:)#i', $url)) {
            return null;
        }
        if (strpos($url, '//') === 0) {
            $url = (isset($this->request->server['HTTPS']) && $this->request->server['HTTPS']) ? 'https:' . $url : 'http:' . $url;
        }
        if ($url[0] === '/') {
            $url = $this->getBaseUrl() . ltrim($url, '/');
        } elseif (!preg_match('#^https?://#i', $url)) {
            $url = $this->getBaseUrl() . ltrim($url, '/');
        }
        $parts = parse_url($url);
        if (!$parts || empty($parts['host']) || empty($parts['path'])) {
            return null;
        }
        $path = '/' . ltrim($parts['path'], '/');
        return array(
            'host' => strtolower(trim($parts['host'])),
            'path' => $path,
            'query' => isset($parts['query']) ? trim($parts['query']) : '',
            'extension' => strtolower(pathinfo($path, PATHINFO_EXTENSION))
        );
    }

    private function isSupportedImageUrl($url) {
        $origin = $this->extractOrigin($url);
        return $origin !== null && in_array($origin['extension'], self::SUPPORTED_IMAGE_EXTENSIONS, true);
    }

    private function isWebpixUrl($url) {
        $host = parse_url($this->getCdnHost(), PHP_URL_HOST);
        $urlHost = parse_url(trim($url), PHP_URL_HOST);
        return $host && $urlHost && strcasecmp($host, $urlHost) === 0;
    }

    private function isResponsiveImageCandidate($tag, $path, $width, $height) {
        if ($width <= 0) {
            return false;
        }

        $haystack = strtolower($tag . ' ' . $path);
        foreach (array('logo', 'icon', 'avatar', 'badge', 'sprite', 'emoji') as $needle) {
            if (strpos($haystack, $needle) !== false) {
                return false;
            }
        }

        return $width >= self::MIN_RESPONSIVE_WIDTH;
    }

    private function getResponsiveWidths($originalWidth) {
        $base = array(320, 420, 560, 700, 960, 1200, 1440);
        $widths = array();
        foreach ($base as $width) {
            if ($originalWidth <= 0 || $width < $originalWidth) {
                $widths[] = $width;
            }
        }
        if ($originalWidth > 0) {
            $widths[] = $originalWidth;
        }
        return array_values(array_unique($widths));
    }

    private function scaleHeight($targetWidth, $originalWidth, $originalHeight) {
        return ($targetWidth > 0 && $originalWidth > 0 && $originalHeight > 0) ? max(1, (int)round($originalHeight * ($targetWidth / $originalWidth))) : 0;
    }

    private function buildImageSourcePath($source, $width, $height, $quality, $format, $resizeMode) {
        $params = array();
        if ($width > 0) {
            $params[] = 'w_' . $width;
        }
        if ($height > 0) {
            $params[] = 'h_' . $height;
        }
        $params[] = 'q_' . $quality;
        $params[] = 'f_' . $format;
        if ($resizeMode !== 'auto') {
            $params[] = 'rs_' . $resizeMode;
        }
        return implode(',', $params) . '/' . $source;
    }

    private function signPayload($payload) {
        $digest = hash_hmac('sha256', $this->getString('secret_pin') . '|' . $payload, $this->getString('secret_key'), true);
        return $this->base64UrlEncode(substr($digest, 0, 12));
    }

    private function encryptToken($path, $target, $prefix, $query = '') {
        $secretKey = $this->getString('secret_key');
        $secretPin = $this->getString('secret_pin');
        $encryptKey = $this->getString('encrypt_key');
        $keyMaterial = $encryptKey !== '' ? hash('sha256', $encryptKey, true) : hash('sha256', $secretKey . '|' . $secretPin . '|enc', true);
        $aad = 'webpix:e1:t=' . $target . ':k=' . $this->getString('cloud_name') . ':p=' . $prefix;
        $payloadData = array('p' => $path);
        if ($query !== '') {
            $payloadData['q'] = $query;
        }
        $payload = json_encode($payloadData, JSON_UNESCAPED_SLASHES);
        $nonce = substr(hash_hmac('sha256', $aad . '|' . $payload, $keyMaterial, true), 0, 12);
        $tag = '';
        $ciphertext = openssl_encrypt($payload, 'aes-256-gcm', $keyMaterial, OPENSSL_RAW_DATA, $nonce, $tag, $aad);
        return $ciphertext === false ? '' : $this->base64UrlEncode(chr(1) . $nonce . $ciphertext . $tag);
    }

    private function base64UrlEncode($value) {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function extractDimensions($tag, $src = '') {
        $width = $this->extractPositiveIntAttribute($tag, 'width');
        $height = $this->extractPositiveIntAttribute($tag, 'height');

        if ($width <= 0) {
            $width = $this->extractPositiveIntAttribute($tag, 'data-width');
        }

        if ($height <= 0) {
            $height = $this->extractPositiveIntAttribute($tag, 'data-height');
        }

        if (($width <= 0 || $height <= 0) && preg_match('/\sstyle=["\']([^"\']+)["\']/i', $tag, $styleMatch)) {
            $style = $styleMatch[1];

            if ($width <= 0 && preg_match('/(?:^|;)\s*(?:width|max-width)\s*:\s*([0-9]+)(?:px)?\b/i', $style, $widthMatch)) {
                $width = max(0, (int)$widthMatch[1]);
            }

            if ($height <= 0 && preg_match('/(?:^|;)\s*(?:height|max-height)\s*:\s*([0-9]+)(?:px)?\b/i', $style, $heightMatch)) {
                $height = max(0, (int)$heightMatch[1]);
            }
        }

        if (($width <= 0 || $height <= 0) && $src !== '') {
            $urlPath = parse_url(html_entity_decode($src, ENT_QUOTES, 'UTF-8'), PHP_URL_PATH);
            $path = $urlPath ? $urlPath : $src;

            if (preg_match('/(?:^|[-_\/])([1-9][0-9]{0,4})x([1-9][0-9]{0,4})(?=[^0-9]|$)/i', $path, $sizeMatch)) {
                if ($width <= 0) {
                    $width = (int)$sizeMatch[1];
                }

                if ($height <= 0) {
                    $height = (int)$sizeMatch[2];
                }
            }
        }

        return array(
            'width' => $width,
            'height' => $height
        );
    }

    private function extractAttribute($tag, $attribute) {
        return preg_match('/\s' . preg_quote($attribute, '/') . '=["\']([^"\']+)["\']/i', $tag, $match) ? trim($match[1]) : '';
    }

    private function extractPositiveIntAttribute($tag, $attribute) {
        return preg_match('/\s' . preg_quote($attribute, '/') . '=["\']?([0-9]+)(?:px)?["\']?/i', $tag, $match) ? max(0, (int)$match[1]) : 0;
    }

    private function buildUrlFromParts($parts) {
        if (empty($parts['host'])) {
            return '';
        }
        $scheme = isset($parts['scheme']) ? $parts['scheme'] . '://' : 'https://';
        $port = isset($parts['port']) ? ':' . (int)$parts['port'] : '';
        $path = isset($parts['path']) ? $parts['path'] : '';
        $query = !empty($parts['query']) ? '?' . $parts['query'] : '';
        $fragment = !empty($parts['fragment']) ? '#' . $parts['fragment'] : '';
        return $scheme . $parts['host'] . $port . $path . $query . $fragment;
    }

    private function isConfigured() {
        return $this->getBool('status') && $this->getString('cloud_name') !== '' && $this->getString('secret_key') !== '' && $this->getString('secret_pin') !== '';
    }

    private function getCdnHost() {
        if ($this->getBool('custom_cdn') && $this->getString('custom_hostname') !== '') {
            return $this->normalizeHost($this->getString('custom_hostname'));
        }
        return self::DEFAULT_CDN_HOST;
    }

    private function getBaseUrl() {
        return defined('HTTPS_SERVER') && HTTPS_SERVER ? HTTPS_SERVER : HTTP_SERVER;
    }

    private function normalizeHost($host) {
        $host = trim($host);
        if ($host === '') {
            return '';
        }
        if (!preg_match('#^https?://#i', $host)) {
            $host = 'https://' . $host;
        }
        return rtrim($host, '/');
    }

    private function getBool($key) {
        return (bool)$this->config->get('module_webpix_optimizer_' . $key);
    }

    private function getString($key, $default = '') {
        $value = $this->config->get('module_webpix_optimizer_' . $key);
        return $value === null || $value === '' ? $default : trim((string)$value);
    }
}
