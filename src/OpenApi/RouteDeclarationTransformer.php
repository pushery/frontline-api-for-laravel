<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\OpenApi;

use Dedoc\Scramble\Contracts\OperationTransformer;
use Dedoc\Scramble\Exceptions\OpenApiReferenceTargetNotFoundException;
use Dedoc\Scramble\GeneratorConfig;
use Dedoc\Scramble\Support\Generator\Header;
use Dedoc\Scramble\Support\Generator\MediaType;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\SecurityRequirement;
use Dedoc\Scramble\Support\Generator\SecuritySchemes\HttpSecurityScheme;
use Dedoc\Scramble\Support\Generator\Types\ArrayType;
use Dedoc\Scramble\Support\Generator\Types\IntegerType;
use Dedoc\Scramble\Support\Generator\Types\ObjectType;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Dedoc\Scramble\Support\Generator\Types\Type;
use Dedoc\Scramble\Support\RouteInfo;
use LogicException;
use Pushery\FrontlineApi\Routing\Behavior;
use Pushery\FrontlineApi\Routing\RouteDeclarations;

/**
 * Writes what a route on the API host declares for the gateway into its operation of the OpenAPI
 * document Scramble generates, from the same declaration the route list of the product sheet is
 * written from, so the two cannot disagree.
 *
 * A checked route requires the `bearer` scheme, whose `bearerFormat` is `frontline-key/1`, with its
 * ability as the role, or with no role where it needs no ability, and names its limit class;
 * a route the gateway lets through without a key requires no scheme and names its guard limit. A
 * stealth route, which the gateway hides from every caller without its ability, is left out of the
 * document by HideStealthRoutes, which this transformer adds to the configuration it runs under, and
 * so is the gateway's health probe, which the gateway calls itself and answers to every other caller
 * as a path it does not know. Every other declared operation names its behavior, its effect and the
 * largest request body the gateway forwards, and a route whose operations the gateway counts apart
 * names their header and each operation with its limit class. A stream of server-sent events
 * describes one event as the item schema of `text/event-stream`, which a document of OpenAPI 3.2
 * carries and one of 3.1 leaves out. Every response loses the `Transfer-Encoding` header Scramble
 * requires of a streamed one, which belongs to one connection and does not exist in HTTP/2.
 *
 * Each declared operation also names the refusals of the gateway it can meet because of what its
 * route declares, each a reference to a response among the document's components in the format of
 * the gateway's errors, whose schema is FrontlineErrorDocument: every operation 429, one that
 * answers in JSON:API 406, a checked one 401 and 403, and one that takes a body 413 and 415. A
 * status the operation describes itself keeps the application's description, and so does a response
 * or schema the document defines under the same name. The one exception is the 429 of a route behind
 * `throttle:frontline`, whose limits repeat the gateway's: the operation refers to the gateway's 429
 * there in place of one the document read from that throttle.
 *
 * Attach it with `Scramble::configure()->withOperationTransformers(RouteDeclarationTransformer::class)`.
 * Routes on other hosts are left as Scramble describes them, and so is a route on the API host
 * without a name: the product sheet carries a route by its name, and the route list refuses one
 * without, so the document leaves that refusal to them rather than stop for every route.
 */
final readonly class RouteDeclarationTransformer implements OperationTransformer
{
    /**
     * The name of the security scheme the API keys are sent with, as `Authorization: Bearer <key>`.
     */
    public const string SECURITY_SCHEME = 'bearer';

    /**
     * The name of the gateway's error document among the schemas of the document, the body of every
     * refusal of the gateway.
     */
    public const string ERROR_DOCUMENT = 'FrontlineErrorDocument';

    /** The format of the API keys, as the scheme names it in `bearerFormat`. */
    private const string KEY_FORMAT = 'frontline-key/1';

    private const string EVENT_STREAM = 'text/event-stream';

    /** The media type of JSON:API, in which the gateway answers every error. */
    private const string JSON_API = 'application/vnd.api+json';

    /**
     * Each refusal of the gateway an operation can meet because of what its route declares, by its
     * status: the name of its response among the document's components, the code of its error, and
     * what it says.
     */
    private const array REFUSALS = [
        401 => ['FrontlineUnauthenticated', 'unauthenticated', 'The gateway refused the request, which carries no valid key.'],
        403 => ['FrontlineForbidden', 'forbidden', 'The gateway refused the key, which lacks the ability the route requires or whose rules do not let it call this route or call from this address.'],
        406 => ['FrontlineNotAcceptable', 'not_acceptable', 'The gateway refused the request: every instance of the JSON:API media type in its `Accept` header carries a parameter other than `ext` and `profile`, the weight `q` aside, which JSON:API 1.1 refuses.'],
        413 => ['FrontlinePayloadTooLarge', 'payload_too_large', 'The gateway refused the request, whose body is larger than the route takes.'],
        415 => ['FrontlineUnsupportedMediaType', 'unsupported_media_type', 'The gateway refused the request, whose body has a media type the route does not take.'],
        429 => ['FrontlineRateLimited', 'rate_limited', "The gateway refused the request at a limit: the key's for the route's limit class, the guard limit of a route it lets through without a key, or the one on invalid keys from one address."],
    ];

    public function __construct(private OpenApi $openApi, private RouteDeclarations $declarations, private GeneratorConfig $config) {}

    public function handle(Operation $operation, RouteInfo $routeInfo): void
    {
        if ($this->declarations->isHealthProbe($routeInfo->route)) {
            $this->hide($operation);

            return;
        }

        $name = $routeInfo->route->getName();

        if ($name === null || $name === '' || ! in_array($routeInfo->route, $this->declarations->routes(), true)) {
            return;
        }

        $declaration = $this->declarations->declarationOf($routeInfo->route);
        $entry = $declaration->entry;

        if ($entry['stealth']) {
            $this->hide($operation);

            return;
        }

        if ($entry['behavior'] === Behavior::Bypassed->value) {
            $operation->security = [];
            $operation->setExtensionProperty('frontline-guard-limit', $entry['guard_limit']);
        } else {
            $this->defineScheme();
            $operation->security = [new SecurityRequirement([self::SECURITY_SCHEME => $entry['ability'] === null ? [] : [$entry['ability']]])];
            $operation->setExtensionProperty('frontline-limit-class', $entry['limit_class']);

            if ($entry['operations'] !== null) {
                $operation->setExtensionProperty('frontline-operation-header', $entry['operation_header']);
                $operation->setExtensionProperty('frontline-operations', $entry['operations']);
            }
        }

        $operation->setExtensionProperty('frontline-behavior', $entry['behavior']);
        $operation->setExtensionProperty('frontline-effect', $entry['effect']);
        $operation->setExtensionProperty('frontline-max-body-bytes', $entry['max_body_bytes']);

        if ($entry['stream']) {
            $this->describeEvents($operation);
        }

        $this->dropTransferEncoding($operation);
        $this->addRefusals(
            $operation,
            $entry['behavior'] === Behavior::Checked->value,
            $entry['max_body_bytes'] > 0,
            in_array(self::JSON_API, $entry['media_types']['response'], true),
            $declaration->secondLine,
        );
    }

    /**
     * Marks the operation of a stealth route or of the health probe for HideStealthRoutes, which takes
     * it out of the document, and adds that transformer to the configuration the document is generated
     * under where it is missing, so that attaching this transformer alone keeps both out.
     */
    private function hide(Operation $operation): void
    {
        $operation->setAttribute(HideStealthRoutes::MARK, true);

        if (! in_array(HideStealthRoutes::class, $this->config->documentTransformers->all(), true)) {
            $this->config->withDocumentTransformers(HideStealthRoutes::class);
        }
    }

    /**
     * Takes `Transfer-Encoding` out of every response of the operation. Scramble requires it of every
     * response it reads as streamed, an event stream, a JSON stream or a download alike, while the
     * header belongs to one connection: a client of the API host only ever has one with the gateway,
     * and HTTP/2 has no such header.
     */
    private function dropTransferEncoding(Operation $operation): void
    {
        foreach ($operation->responses ?? [] as $response) {
            if ($response instanceof Response) {
                $response->removeHeader('Transfer-Encoding');
            }
        }
    }

    /**
     * Adds the scheme the requirements name, unless the document defines one of that name already.
     */
    private function defineScheme(): void
    {
        if (! isset($this->openApi->components->securitySchemes[self::SECURITY_SCHEME])) {
            $this->openApi->components->addSecurityScheme(self::SECURITY_SCHEME, new HttpSecurityScheme('bearer', self::KEY_FORMAT)->setDescription('An API key of the product, sent as `Authorization: Bearer <key>`.'));
        }
    }

    /**
     * Refers the operation to each refusal of the gateway it can meet, unless it describes that status
     * itself. Any request can reach a limit; a route that answers in JSON:API also refuses an `Accept`
     * header that JSON:API 1.1 does not let it answer, a checked route a request without a valid key
     * and a key it does not let call, and a route that takes a body one too large or of a media type it
     * does not take. The limits behind the throttle of the second line repeat the gateway's, so on such
     * a route a 429 the operation describes, which a document reads from that throttle, gives way to
     * the gateway's.
     */
    private function addRefusals(Operation $operation, bool $checked, bool $takesBody, bool $answersJsonApi, bool $secondLine): void
    {
        foreach (self::REFUSALS as $status => [$name, $code, $description]) {
            $meets = match ($status) {
                401, 403 => $checked,
                406 => $answersJsonApi,
                413, 415 => $takesBody,
                default => true,
            };

            if ($status === 429 && $secondLine) {
                $this->forget($operation, $status);
            }

            if ($meets && ! $this->describes($operation, $status)) {
                $operation->addResponse($this->refusal($status, $name, "{$description} The error's `code` is `{$code}`."));
            }
        }
    }

    /**
     * Whether the operation describes the status itself, with a response or a reference to one of the
     * document's.
     */
    private function describes(Operation $operation, int $status): bool
    {
        return array_any($operation->responses ?? [], fn (Response|Reference $response): bool => $this->answers($response, $status));
    }

    /**
     * Takes every response out of the operation that describes the status, and keeps the others in
     * their order.
     */
    private function forget(Operation $operation, int $status): void
    {
        $operation->responses = array_values(array_filter(
            $operation->responses ?? [],
            fn (Response|Reference $response): bool => ! $this->answers($response, $status),
        ));
    }

    /**
     * Whether a response, or the response a reference leads to, answers with the status. A reference
     * that leads to nothing the document holds answers nothing, as Scramble writes no response for it.
     */
    private function answers(Response|Reference $response, int $status): bool
    {
        if ($response instanceof Reference) {
            try {
                $response = $response->resolve();
            } catch (OpenApiReferenceTargetNotFoundException|LogicException) {
                return false;
            }
        }

        return $response instanceof Response && (string) $response->code === (string) $status;
    }

    /**
     * The reference to the response of a refusal among the document's components, which gets it unless
     * it holds a response of that name already: the gateway's error document as its body, and the
     * header the refusal carries, if any.
     */
    private function refusal(int $status, string $name, string $description): Reference
    {
        $components = $this->openApi->components;
        $reference = new Reference('responses', $name, $components);

        if (! $components->has($reference)) {
            $components->add($reference, Response::make($status)
                ->setDescription($description)
                ->setContent(self::JSON_API, $this->errorDocument())
                ->setHeaders($this->headersOf($status)));
        }

        return $reference;
    }

    /**
     * The headers a refusal carries besides those of every answer of the gateway: the scheme to send a
     * key with on a 401, and the seconds to wait on a 429.
     *
     * @return array<string, Header>
     */
    private function headersOf(int $status): array
    {
        return match ($status) {
            401 => ['WWW-Authenticate' => new Header(
                description: 'The scheme to send a key with: `Bearer`.',
                required: true,
                schema: $this->schemaOf(new StringType),
            )],
            429 => ['Retry-After' => new Header(
                description: 'The seconds to wait before the next request.',
                required: true,
                schema: $this->schemaOf(new IntegerType),
            )],
            default => [],
        };
    }

    /**
     * The reference to the gateway's error document among the document's schemas, which gets it unless
     * it holds a schema of that name already: one error, with its status as text, its code, title and
     * detail, the part of the request it points at where there is one, and the id of the request in
     * its meta.
     */
    private function errorDocument(): Reference
    {
        $components = $this->openApi->components;
        $reference = new Reference('schemas', self::ERROR_DOCUMENT, $components);

        if ($components->has($reference)) {
            return $reference;
        }

        $source = new ObjectType;
        $source->addProperty('pointer', new StringType()->setDescription('The member of the request body, as a JSON Pointer.'));
        $source->addProperty('parameter', new StringType()->setDescription('The query parameter.'));
        $source->addProperty('header', new StringType()->setDescription('The request header.'));
        $source->setDescription('The part of the request the error points at.');

        $meta = new ObjectType;
        $meta->addProperty('request_id', new StringType()->setDescription('The id of the request, the same as in the `Request-Id` header.'));
        $meta->setRequired(['request_id']);

        $error = new ObjectType;
        $error->addProperty('status', new StringType()->setDescription('The status of the answer, as text.'));
        $error->addProperty('code', new StringType()->setDescription('What went wrong, one code for each kind of error.'));
        $error->addProperty('title', new StringType()->setDescription('The title of the code.'));
        $error->addProperty('detail', new StringType()->setDescription('What went wrong with this request, and what to do about it.'));
        $error->addProperty('source', $source);
        $error->addProperty('meta', $meta);
        $error->setRequired(['status', 'code', 'title', 'detail', 'meta']);

        $errors = new ArrayType;
        $errors->setItems($error);

        $document = new ObjectType;
        $document->addProperty('errors', $errors);
        $document->setRequired(['errors']);

        return $components->addSchema(self::ERROR_DOCUMENT, $this->schemaOf($document));
    }

    /**
     * Describes one server-sent event in every response of the operation that streams them.
     */
    private function describeEvents(Operation $operation): void
    {
        foreach ($operation->responses ?? [] as $response) {
            if (! $response instanceof Response || ! isset($response->content[self::EVENT_STREAM])) {
                continue;
            }

            // getMediaType() wraps a bare schema in a MediaType it does not store, so the media type
            // is written back with addContent(), or the item schema would be set on a copy.
            $mediaType = $response->getMediaType(self::EVENT_STREAM);

            if ($mediaType instanceof MediaType) {
                $response->addContent(self::EVENT_STREAM, $mediaType->setItemSchema($this->schemaOf($this->event())));
            }
        }
    }

    /**
     * One server-sent event, with the fields the event stream format defines.
     */
    private function event(): ObjectType
    {
        $event = new ObjectType;
        $event->addProperty('event', new StringType()->setDescription('The name of the event; an event without one is a `message`.'));
        $event->addProperty('data', new StringType()->setDescription('The data of the event.'));
        $event->addProperty('id', new StringType()->setDescription('The id a client sends back as `Last-Event-ID` when it reconnects.'));
        $event->addProperty('retry', new IntegerType()->setDescription('The milliseconds a client waits before it reconnects.'));
        $event->setRequired(['data']);

        return $event;
    }

    /**
     * A schema of the type.
     */
    private function schemaOf(Type $type): Schema
    {
        $schema = new Schema;
        $schema->type = $type;

        return $schema;
    }
}
