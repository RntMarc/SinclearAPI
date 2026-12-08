<?php

declare(strict_types=1);

namespace Sinclear\Api\Support;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Zentrale Erkennung des Low-Data-/Datensparmodus.
 *
 * Genutzt von der globalen `MediaQualityMiddleware` und vom Chat-Controller,
 * damit Chat-Anhaenge dieselbe Vorschau-Semantik wie alle anderen Bilder
 * erhalten.
 */
final class MediaQuality
{
    public static function isLowData(ServerRequestInterface $request): bool
    {
        if (strtolower($request->getHeaderLine('X-Media-Quality')) === 'low') {
            return true;
        }
        if (strtolower($request->getHeaderLine('Save-Data')) === 'on') {
            return true;
        }
        return ($request->getQueryParams()['media'] ?? null) === 'low';
    }
}
