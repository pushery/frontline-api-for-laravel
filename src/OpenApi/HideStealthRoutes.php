<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\OpenApi;

use Dedoc\Scramble\Contracts\DocumentTransformer;
use Dedoc\Scramble\OpenApiContext;
use Dedoc\Scramble\OpenApiVersion;
use Dedoc\Scramble\Support\Generator\Components;
use Dedoc\Scramble\Support\Generator\Contracts\OpenApiSerializable;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\Tag;

/**
 * Takes the operations of the routes the gateway hides out of the OpenAPI document, with every path,
 * tag and component that only they brought into it: those of stealth routes and the one of the
 * gateway's health probe.
 *
 * The gateway answers a caller without the ability of a stealth route as it answers a path that does
 * not exist, so a document that lists the route tells every reader what the gateway hides. It answers
 * every caller on the path of its health probe the same way, since it calls the probe itself, so a
 * document that lists the probe offers a request no caller can make. Scramble builds an operation for
 * every route it describes and lets an operation transformer change it, never drop it, so the
 * package's operation transformer marks these operations and adds this transformer to the
 * configuration it runs under. By the time this one runs, the marked operations have named their tags
 * and referred to their schemas and responses. A tag of the document that only a removed operation
 * names goes with it, and so does a schema or a response that a removed operation referred to and
 * nothing left refers to, one that only such a schema referred to included. A schema that refers to
 * itself stays, since its own definition refers to it.
 */
final readonly class HideStealthRoutes implements DocumentTransformer
{
    /** The attribute that marks the operation of a stealth route or of the health probe. */
    public const string MARK = 'frontline-stealth';

    public function handle(OpenApi $document, OpenApiContext $context): void
    {
        $hidden = $this->takeOut($document);

        if ($hidden === []) {
            return;
        }

        $this->dropTags($document, $hidden);
        $this->dropComponents($document, $context->config->openApiVersion(), $hidden);
    }

    /**
     * Takes every marked operation out of its path, and every path it leaves without an operation.
     *
     * @return list<Operation>
     */
    private function takeOut(OpenApi $document): array
    {
        $hidden = [];

        foreach ($document->paths as $index => $path) {
            $marked = array_filter($path->operations, static fn (Operation $operation): bool => $operation->getAttribute(self::MARK) === true);

            if ($marked === []) {
                continue;
            }

            $hidden = [...$hidden, ...array_values($marked)];
            $path->operations = array_diff_key($path->operations, $marked);

            if ($path->operations === [] && $path->additionalOperations === []) {
                unset($document->paths[$index]);
            }
        }

        $document->paths = array_values($document->paths);

        return $hidden;
    }

    /**
     * Drops each tag of the document that a removed operation names and no remaining one does.
     *
     * @param  list<Operation>  $hidden
     */
    private function dropTags(OpenApi $document, array $hidden): void
    {
        $remaining = [];

        foreach ($document->paths as $path) {
            $remaining = [...$remaining, ...array_values($path->operations), ...array_values($path->additionalOperations)];
        }

        $gone = array_diff($this->tagsOf($hidden), $this->tagsOf($remaining));

        $document->tags = array_values(array_filter($document->tags, static fn (Tag $tag): bool => ! in_array($tag->name, $gone, true)));
    }

    /**
     * The tags the operations name.
     *
     * @param  list<Operation>  $operations
     * @return list<string>
     */
    private function tagsOf(array $operations): array
    {
        $tags = [];

        foreach ($operations as $operation) {
            $tags = [...$tags, ...array_values(array_filter($operation->tags, is_string(...)))];
        }

        return $tags;
    }

    /**
     * Drops each schema and response of the components that a removed operation referred to and
     * nothing left in the document refers to, round after round while one goes: a schema that only a
     * dropped one referred to goes in the round after it.
     *
     * @param  list<Operation>  $hidden
     */
    private function dropComponents(OpenApi $document, OpenApiVersion $version, array $hidden): void
    {
        $components = $document->components;
        $removed = implode("\n", array_map(fn (Operation $operation): string => $this->json($operation, $version), $hidden));

        do {
            $left = $this->json($document, $version);
            $before = count($components->schemas) + count($components->responses);

            foreach ($components->schemas as $name => $schema) {
                if ($this->onlyRemovedReferTo($this->reference('schemas', $name, $components, $version), $removed, $left)) {
                    $removed .= "\n".$this->json($schema, $version);
                    $components->removeSchema($name);
                }
            }

            foreach ($components->responses as $name => $response) {
                if ($this->onlyRemovedReferTo($this->reference('responses', $name, $components, $version), $removed, $left)) {
                    $removed .= "\n".$this->json($response, $version);
                    $components->removeResponse($name);
                }
            }
        } while (count($components->schemas) + count($components->responses) < $before);
    }

    /**
     * How the document refers to a component, as the `$ref` member of its JSON: Scramble serializes a
     * component under a name that can differ from the one it is kept under.
     */
    private function reference(string $kind, string $name, Components $components, OpenApiVersion $version): string
    {
        return trim($this->json(new Reference($kind, $name, $components), $version), '{}');
    }

    /**
     * Whether something removed refers to the component and nothing left does.
     */
    private function onlyRemovedReferTo(string $reference, string $removed, string $left): bool
    {
        return str_contains($removed, $reference) && ! str_contains($left, $reference);
    }

    /**
     * An item of the document as the JSON of the version the document is written in.
     */
    private function json(OpenApiSerializable $item, OpenApiVersion $version): string
    {
        return json_encode($version === OpenApiVersion::V3_1 ? $item->serializeAs31() : $item->serializeAs32(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
