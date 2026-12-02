<?php
declare(strict_types=1);

namespace OpenGraph\Branding;

use OpenGraph\Core\HttpException;

/**
 * Identifies an uploaded image by its content (never by the client-sent name or
 * MIME type), checks it decodes, and sanitises SVG.
 */
final class ImageInspector
{
    private const MAX_DIMENSION = 10000;

    /**
     * @param list<string> $allowed allowed MIME types
     * @return array{mime:string,data:string,width:?int,height:?int}
     */
    public static function inspect(string $data, array $allowed): array
    {
        if ($data === '') {
            throw new HttpException(422, 'Arquivo vazio.');
        }
        $mime = self::detect($data);
        if ($mime === null || !in_array($mime, $allowed, true)) {
            throw new HttpException(422, 'Formato não suportado. Permitidos: ' . self::labels($allowed) . '.');
        }
        if ($mime === 'image/svg+xml') {
            $data = SvgSanitizer::sanitize($data);
            [$w, $h] = SvgSanitizer::dimensions($data);
            return ['mime' => $mime, 'data' => $data, 'width' => $w, 'height' => $h];
        }
        $info = @getimagesizefromstring($data);
        if ($info === false || empty($info[0]) || empty($info[1])) {
            throw new HttpException(422, 'Imagem corrompida ou ilegível.');
        }
        $expected = [
            'image/png' => IMAGETYPE_PNG, 'image/jpeg' => IMAGETYPE_JPEG,
            'image/webp' => IMAGETYPE_WEBP, 'image/x-icon' => IMAGETYPE_ICO,
        ][$mime];
        if ($info[2] !== $expected) {
            throw new HttpException(422, 'O conteúdo do arquivo não corresponde ao formato detectado.');
        }
        if ($info[0] > self::MAX_DIMENSION || $info[1] > self::MAX_DIMENSION) {
            throw new HttpException(422, 'Imagem muito grande (máximo ' . self::MAX_DIMENSION . ' px por lado).');
        }
        return ['mime' => $mime, 'data' => $data, 'width' => (int) $info[0], 'height' => (int) $info[1]];
    }

    /** Magic-byte sniffing. */
    public static function detect(string $data): ?string
    {
        if (str_starts_with($data, "\x89PNG\r\n\x1a\n")) {
            return 'image/png';
        }
        if (str_starts_with($data, "\xFF\xD8\xFF")) {
            return 'image/jpeg';
        }
        if (strlen($data) >= 12 && substr($data, 0, 4) === 'RIFF' && substr($data, 8, 4) === 'WEBP') {
            return 'image/webp';
        }
        if (strlen($data) >= 6 && substr($data, 0, 4) === "\x00\x00\x01\x00" && unpack('v', substr($data, 4, 2))[1] > 0) {
            return 'image/x-icon';
        }
        // SVG: XML text whose root element is <svg>.
        $head = ltrim(substr($data, 0, 4096), "\xEF\xBB\xBF \t\r\n");
        if (preg_match('/^(<\?xml[^>]*>\s*)?(<!--.*?-->\s*)*(<!DOCTYPE[^>]*>\s*)?(<!--.*?-->\s*)*<svg[\s>]/is', $head)) {
            return 'image/svg+xml';
        }
        return null;
    }

    /** @param list<string> $mimes */
    public static function labels(array $mimes): string
    {
        $map = ['image/png' => 'PNG', 'image/jpeg' => 'JPG', 'image/webp' => 'WebP', 'image/svg+xml' => 'SVG', 'image/x-icon' => 'ICO'];
        return implode(', ', array_map(fn ($m) => $map[$m] ?? $m, $mimes));
    }

    public static function extension(string $mime): string
    {
        return ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'image/svg+xml' => 'svg', 'image/x-icon' => 'ico'][$mime] ?? 'bin';
    }
}
