<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Routing;

use Illuminate\Contracts\Config\Repository;
use Pushery\FrontlineApi\Support\EnvValue;

/**
 * The API host that `frontline-api.host` names, read by the rule the config file applies to
 * `FRONTLINE_API_HOST`: a host name in lower case, without a scheme or a port.
 *
 * A value can reach the configuration past the check its file makes, as a literal in a published
 * file or one set while the application runs, so every reader of the API host reads it here. One
 * of another form names no API host. Laravel matches the domain of a route regardless of case and
 * Symfony returns the host of a request in lower case, so the host read here compares with both.
 *
 * Part of the public API, because the configuration file this package publishes takes the form of
 * the host from FORM. Once published, the file runs in the host's own namespace, and a host that
 * analyzes its configuration reads a call there into a class the package marks internal as an error
 * it cannot fix without editing a published file.
 */
final class ApiHost
{
    /**
     * A host name: labels of 1 to 63 lower-case letters, digits and inner hyphens, joined by dots.
     */
    public const string FORM = '/\A[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*\z/';

    /**
     * The API host in lower case, or null while the setting names none or holds another form.
     */
    public static function in(Repository $config): ?string
    {
        return EnvValue::matching($config->get('frontline-api.host'), self::FORM);
    }
}
