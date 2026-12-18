<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Routing;

use Illuminate\Http\Request;

/**
 * The header a route names its operations by, and the operation a request names through it.
 *
 * The operation of a request is the value of the route's header. On a route whose header is
 * `mcp-method` it follows the Model Context Protocol instead: the value of `Mcp-Method`, and for a
 * method that calls, reads or gets something by name, that method, a colon and the value of
 * `Mcp-Name`, such as `tools/call:search`, for a request that names protocol version 2026-07-28 or a
 * later one. A name the request sends in Base64, as `=?base64?…?=`, is the text it decodes to. A
 * header counts only when the request sends it exactly once, with a value that is not empty, as the
 * gateway reads it. A request that names no operation this way counts as `other`, the name the
 * gateway counts every undeclared operation under, unless {@see self::faultOf()} names a header that
 * leaves it without one the limits could rely on, such as a header the operation rests on sent more
 * than once: such a request is refused.
 *
 * Neither this class nor the gateway reads the message, so on such a route the operation rests on the
 * MCP server refusing a request whose `Mcp-Method` or `Mcp-Name` does not match the message it
 * carries, as protocol version 2026-07-28 requires of every server. A server of `laravel/mcp` answers
 * such a request with 400 and the JSON-RPC error -32020 before any tool runs. A route that names this
 * header in front of another server needs one that does the same, or a call could name one operation
 * and run another.
 */
final class OperationHeader
{
    /**
     * The operation header of a route whose operations follow the Model Context Protocol.
     */
    public const string MCP = 'mcp-method';

    /**
     * The first version of the Model Context Protocol whose headers name the operation.
     */
    public const string MCP_VERSION = '2026-07-28';

    /**
     * The name every operation a route does not declare counts under.
     */
    public const string OTHER = 'other';

    /**
     * The methods whose operation also names what they call, read or get.
     */
    private const array MCP_NAMED_METHODS = ['tools/call', 'resources/read', 'prompts/get'];

    /**
     * The marks around a value of `Mcp-Name` that carries its name in Base64.
     */
    private const string BASE64_START = '=?base64?';

    private const string BASE64_END = '?=';

    /**
     * The operation the request names through the header, or null where it names none.
     *
     * @param  string  $header  the route's operation header, in lower case
     */
    public static function operationOf(Request $request, string $header): ?string
    {
        if ($header !== self::MCP) {
            return self::sentOnce($request, $header);
        }

        $method = self::sentOnce($request, 'Mcp-Method');

        if (! self::namesOperations(self::sentOnce($request, 'MCP-Protocol-Version')) || $method === null) {
            return null;
        }

        if (! in_array($method, self::MCP_NAMED_METHODS, true)) {
            return $method;
        }

        $sent = self::sentOnce($request, 'Mcp-Name');
        $name = $sent === null ? null : self::nameOf($sent);

        return $name === null || $name === '' ? null : $method.':'.$name;
    }

    /**
     * The header that leaves a request without an operation the limits could rely on, or null where
     * none does. A header the operation rests on that the request sends more than once is one, since
     * the gateway cannot tell which of the copies the application reads. On a route whose header is
     * not `mcp-method` that is the route's header, written as the gateway writes it, with the letter
     * at its start and each letter after a hyphen in capitals, such as `Batch-Operation`. On a route
     * whose header is `mcp-method` it is, in the gateway's order, `MCP-Protocol-Version` for a request
     * that sends no version, sends it twice, or sends one of another form or before 2026-07-28, since the
     * protocol asks a server to compare the headers with the message only from that version on, so a
     * server may run the tools of an earlier version without comparing any of them, then
     * `Mcp-Method` for a method sent twice, then, for a method that calls, reads or gets something by
     * name, `Mcp-Name` for a name sent twice or in Base64 that does not decode, which a server may
     * decode more leniently. The gateway refuses such a request outside observe mode, and Laravel's
     * own limits refuse it in either mode, both as `malformed_request` with this header as its source.
     *
     * @param  string  $header  the route's operation header, in lower case
     */
    public static function faultOf(Request $request, string $header): ?string
    {
        if ($header !== self::MCP) {
            return self::sentMoreThanOnce($request, $header) ? ucwords($header, '-') : null;
        }

        if (! self::namesOperations(self::sentOnce($request, 'MCP-Protocol-Version'))) {
            return 'MCP-Protocol-Version';
        }

        if (self::sentMoreThanOnce($request, 'Mcp-Method')) {
            return 'Mcp-Method';
        }

        if (! in_array(self::sentOnce($request, 'Mcp-Method'), self::MCP_NAMED_METHODS, true)) {
            return null;
        }

        $name = self::sentOnce($request, 'Mcp-Name');

        return self::sentMoreThanOnce($request, 'Mcp-Name') || ($name !== null && self::nameOf($name) === null) ? 'Mcp-Name' : null;
    }

    /**
     * Whether a request that sends this version of the Model Context Protocol names its operation in
     * its headers: a date of 2026-07-28 or later.
     */
    private static function namesOperations(?string $version): bool
    {
        return $version !== null && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $version) === 1 && strcmp($version, self::MCP_VERSION) >= 0;
    }

    /**
     * The name a value of `Mcp-Name` sends. Between `=?base64?` and `?=` a value carries its name in
     * standard Base64, padded or not, as protocol version 2026-07-28 allows for a name that is no plain
     * header value, and the name is the text it decodes to. Such a value whose Base64 holds a character
     * outside the alphabet, a padding of another length or bits past its last byte, or whose text is no
     * UTF-8, names nothing, and the request is refused, see {@see self::faultOf()}. Every other value
     * is the name itself.
     */
    private static function nameOf(string $value): ?string
    {
        if (! str_starts_with($value, self::BASE64_START)) {
            return $value;
        }

        // The end mark is looked for behind the start mark, as the gateway does: in `=?base64?=` the two
        // marks would share a question mark, and the value is a plain name.
        $rest = substr($value, strlen(self::BASE64_START));

        if (! str_ends_with($rest, self::BASE64_END)) {
            return $value;
        }

        $encoded = substr($rest, 0, -strlen(self::BASE64_END));
        $decoded = base64_decode($encoded, true);

        if ($decoded === false) {
            return null;
        }

        // A text has one encoding in standard Base64, so a value whose padding or last bits differ from
        // that encoding is no Base64 the gateway reads.
        $canonical = base64_encode($decoded);

        return ($encoded === $canonical || $encoded === rtrim($canonical, '=')) && mb_check_encoding($decoded, 'UTF-8') ? $decoded : null;
    }

    /**
     * The value of a header the request sends exactly once, or null for one it leaves out, repeats or
     * sends empty, none of which names anything to the gateway either.
     */
    private static function sentOnce(Request $request, string $name): ?string
    {
        $values = $request->headers->all($name);

        return count($values) === 1 && is_string($values[0]) && $values[0] !== '' ? $values[0] : null;
    }

    /**
     * Whether the request sends a header more than once, an empty copy included, as the gateway
     * counts the copies of a header.
     */
    private static function sentMoreThanOnce(Request $request, string $name): bool
    {
        return count($request->headers->all($name)) > 1;
    }
}
