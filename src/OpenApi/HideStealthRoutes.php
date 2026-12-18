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
 * names goes with it, and so does every schema and response a removed operation reaches, directly or
 * through another, that nothing left in the document reaches: schemas that refer to themselves or to
 * one another included.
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
     * Drops each schema and response of the components that the removed operations reach and the rest
     * of the document does not. An operation reaches the components it refers to and every component
     * those refer to in turn. The rest of the document is all of it but the components the removed
     * operations reach, and what the rest reaches of those, directly or through one another, stays.
     * So a schema that refers to itself goes with the removed operations, and so do schemas that
     * refer to one another, unless something left reaches one of them.
     *
     * @param  list<Operation>  $hidden
     */
    private function dropComponents(OpenApi $document, OpenApiVersion $version, array $hidden): void
    {
        $components = $document->components;
        $reached = $this->reached(
            $this->componentsOf($components, $version),
            array_map(fn (Operation $operation): string => $this->json($operation, $version), $hidden),
        );

        $rest = clone $document;
        $rest->components = clone $components;

        foreach ($reached as $component) {
            $this->remove($rest->components, $component);
        }

        $kept = $this->reached($reached, [$this->json($rest, $version)]);

        foreach (array_diff_key($reached, $kept) as $component) {
            $this->remove($components, $component);
        }
    }

    /**
     * The schemas and responses of the components, each keyed by how the document refers to it.
     *
     * @return array<string, array{kind: 'schemas'|'responses', name: string, definition: string}>
     */
    private function componentsOf(Components $components, OpenApiVersion $version): array
    {
        $found = [];

        // PHP keeps a name of digits alone, such as 404, as an integer key, so each name is read as
        // text before it is passed on.
        foreach (array_map(strval(...), array_keys($components->schemas)) as $name) {
            $found[$this->reference('schemas', $name, $components, $version)] = ['kind' => 'schemas', 'name' => $name, 'definition' => $this->json($components->schemas[$name], $version)];
        }

        foreach (array_map(strval(...), array_keys($components->responses)) as $name) {
            $found[$this->reference('responses', $name, $components, $version)] = ['kind' => 'responses', 'name' => $name, 'definition' => $this->json($components->responses[$name], $version)];
        }

        return $found;
    }

    /**
     * The components the texts refer to, and every component those refer to in turn.
     *
     * @param  array<string, array{kind: 'schemas'|'responses', name: string, definition: string}>  $components
     * @param  list<string>  $texts
     * @return array<string, array{kind: 'schemas'|'responses', name: string, definition: string}>
     */
    private function reached(array $components, array $texts): array
    {
        $reached = [];

        while (($text = array_pop($texts)) !== null) {
            foreach ($components as $reference => $component) {
                if (! isset($reached[$reference]) && str_contains($text, $reference)) {
                    $reached[$reference] = $component;
                    $texts[] = $component['definition'];
                }
            }
        }

        return $reached;
    }

    /**
     * @param  array{kind: 'schemas'|'responses', name: string, definition: string}  $component
     */
    private function remove(Components $components, array $component): void
    {
        if ($component['kind'] === 'schemas') {
            $components->removeSchema($component['name']);

            return;
        }

        $components->removeResponse($component['name']);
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
     * An item of the document as the JSON of the version the document is written in.
     */
    private function json(OpenApiSerializable $item, OpenApiVersion $version): string
    {
        return json_encode($version === OpenApiVersion::V3_1 ? $item->serializeAs31() : $item->serializeAs32(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
