<?php

namespace Warrant\LanguageServer\Features;

use Warrant\DSL\Parsing\ASTNodes\NameNode;
use Warrant\LanguageServer\Documents\Document;
use Warrant\LanguageServer\Documents\Uri;
use Warrant\LanguageServer\Positions\CursorContext;
use Warrant\LanguageServer\Positions\SlotKind;
use Warrant\LanguageServer\Vocabulary\Declaration;
use Warrant\LanguageServer\Vocabulary\IndexedSchema;
use Warrant\LanguageServer\Workspace;
use Warrant\Schema\Abilities\AbilityDefinition;
use Warrant\Schema\Conditions\ConditionDefinition;
use Warrant\Schema\Constants\ConstantDefinition;
use Warrant\Schema\Relations\RowRelationDefinition;
use Warrant\Schema\Relations\UserRelationDefinition;

/**
 * Where a condition, template, row or user relation, ability, constant or
 * schema is used in the project's rule text, for an editor finding its usages or
 * renaming it.
 *
 * A declaration is named by its file and the member in it that declares it,
 * which is how the editor knows it from the PHP: the method or constant of a
 * condition, template, relation, ability or constant, and a schema's class. A
 * name in rule text is a
 * use of it when it is looked up to that declaration as validation looks it up,
 * so the same name meaning another schema's declaration is not. A schema is
 * named in rule text by the key `config/warrant.php` registers it under.
 */
final class Usages
{
    /**
     * The condition, template, relation, ability or constant named at $position, and what
     * declares it: null when the position is on none, or its declaration is not
     * known.
     *
     * @param Workspace $workspace What the server knows.
     * @param Document $document An open document.
     * @param array{line?: int, character?: int} $position An LSP position.
     * @return array{kind: string, name: string, uri: string, member: string}|null
     */
    public static function declarationAt(Workspace $workspace, Document $document, array $position): ?array
    {
        $declaration = Located::at($workspace, $document, $position)?->declaration($workspace->vocabulary());
        if ($declaration === null || $declaration->file === null || $declaration->member === null) {
            return null;
        }

        return ['kind' => self::kindOf($declaration), 'name' => $declaration->name, 'uri' => Uri::fromPath($declaration->file), 'member' => $declaration->member];
    }

    /**
     * The uses in the project's rule text of what $member of $path declares, and
     * for a condition, template, row relation or user relation the names a rename
     * of it must not take: those its kind already has in each schema that has it,
     * with a condition's counted with either relation's, and for a condition,
     * template or user relation those that would change which declaration a name
     * is looked up to. An ability or a constant
     * is not renamed, so it has none, and neither has a schema. Null when $member
     * of $path declares no condition, template, relation, ability, constant or
     * schema the server knows.
     *
     * @param Workspace $workspace What the server knows.
     * @param string $path Absolute path of the file the declaration is in.
     * @param string $member The method or constant that declares it, or the
     *   schema's class.
     * @return array{kind: string, name: string, usages: list<array{uri: string, range: array<string, mixed>}>, taken: list<string>}|null
     */
    public static function of(Workspace $workspace, string $path, string $member): ?array
    {
        return $workspace->remember("usages:{$path}:{$member}", static fn (): ?array => self::search($workspace, $path, $member));
    }

    /**
     * The answer {@see of()} gives, worked out afresh.
     *
     * @return array{kind: string, name: string, usages: list<array{uri: string, range: array<string, mixed>}>, taken: list<string>}|null
     */
    private static function search(Workspace $workspace, string $path, string $member): ?array
    {
        $vocabulary = $workspace->vocabulary();
        $found = null;
        $taken = [];

        foreach ([...array_values($vocabulary->schemas), ...$vocabulary->globals] as $schema) {
            foreach (['ability', 'constant', 'condition', 'template', 'row relation', 'user relation'] as $kind) {
                foreach (self::ofKind($schema, $kind) as $declaration) {
                    if (! self::declares($declaration, $kind, $path, $member)) {
                        continue;
                    }

                    $found ??= [$kind, $declaration->name, $schema->key === null];

                    /* A schema refuses a condition named like either kind of
                       relation, so a condition's rename avoids both, and a
                       relation's avoids the conditions. A row relation and a user
                       relation may share a name. */
                    foreach (match ($kind) {
                        'ability', 'constant' => [],
                        'condition' => ['condition', 'row relation', 'user relation'],
                        'row relation', 'user relation' => ['condition', $kind],
                        default => [$kind],
                    } as $sharing) {
                        array_push($taken, ...array_map('strval', array_keys(self::ofKind($schema, $sharing))));
                    }
                }
            }
        }

        if ($found === null) {
            return self::ofSchema($workspace, $path, $member);
        }

        [$kind, $name, $declaredByAGlobal] = $found;

        /* A condition, template or user relation is looked up in the schema its
           text was written for, then in the global schemas, and the first that
           declares the name is the one it means. A new name a global schema
           already has would hide that global's from every schema's text, and one
           a keyed schema already has would be hidden by it in that schema's, so
           a global's rename avoids every schema's names of its kind, and a keyed
           schema's avoids the globals'. */
        if (in_array($kind, ['condition', 'template', 'user relation'], true)) {
            foreach ($declaredByAGlobal ? [...array_values($vocabulary->schemas), ...$vocabulary->globals] : $vocabulary->globals as $schema) {
                array_push($taken, ...array_map('strval', array_keys(self::ofKind($schema, $kind))));
            }
        }
        $usages = [];

        foreach (self::documentsThatMayWrite($workspace, $kind, $name) as $document) {
            foreach ($workspace->analyze($document) as $fragment) {
                foreach ($fragment->namesWriting($name) as $node) {
                    $span = $node->location->span;

                    if ($span === null) {
                        continue;
                    }

                    $located = new Located($fragment, $span->offset, CursorContext::at(
                        $fragment->analysis->syntax,
                        $span->offset,
                        $workspace->catalog(),
                        $fragment->fragment->schemaKey,
                    ));
                    $declaration = $located->declaration($vocabulary);

                    if ($declaration !== null && self::kindOf($declaration) === $kind && self::declares($declaration, $kind, $path, $member)) {
                        $usages[] = ['uri' => $document->uri, 'range' => $located->rangeOf($document, $span)];
                    }
                }
            }
        }

        $taken = array_values(array_unique(array_diff($taken, [$name])));
        sort($taken);

        return ['kind' => $kind, 'name' => $name, 'usages' => $usages, 'taken' => $taken];
    }

    /**
     * The project's files that may write $name as a $kind. A row relation is
     * only ever written after `its`, and a user relation after `their`, so a
     * file that never writes that word before the name is left out before it is
     * analyzed: a relation is often named like a word most files hold, as `user`
     * is.
     *
     * @return list<Document>
     */
    private static function documentsThatMayWrite(Workspace $workspace, string $kind, string $name): array
    {
        $documents = $workspace->projectDocumentsHolding($name);

        $word = match ($kind) {
            'row relation' => 'its',
            'user relation' => 'their',
            default => null,
        };

        if ($word === null) {
            return $documents;
        }

        $afterWord = '/(?<![\w-])'.$word.'(?:\s|#[^\n]*\n)+'.preg_quote($name, '/').'(?![\w-])/';

        return array_values(array_filter(
            $documents,
            static fn (Document $document): bool => preg_match($afterWord, $document->text) === 1,
        ));
    }

    /**
     * The uses of the schema whose class $member is declared in $path: every
     * place rule text names its key, as a schema or as the frame of its rows.
     * Null when no registered schema is that class.
     *
     * @return array{kind: string, name: string, usages: list<array{uri: string, range: array<string, mixed>}>, taken: list<string>}|null
     */
    private static function ofSchema(Workspace $workspace, string $path, string $member): ?array
    {
        $key = null;

        foreach ($workspace->vocabulary()->schemas as $schemaKey => $schema) {
            if ($schema->file !== null && self::samePath($schema->file, $path) && strcasecmp(ltrim($schema->className, '\\'), ltrim($member, '\\')) === 0) {
                $key = (string) $schemaKey;
                break;
            }
        }

        if ($key === null) {
            return null;
        }

        $usages = [];

        foreach ($workspace->projectDocumentsHolding($key) as $document) {
            foreach ($workspace->analyze($document) as $fragment) {
                foreach (Occurrences::located($workspace, $fragment, $key) as $located) {
                    $span = $located->span();
                    $slot = $located->context->slot;
                    $namesSchema = $slot === SlotKind::Schema || ($slot === SlotKind::Alias && $located->frameNamedBy() === null);

                    if ($span !== null && $namesSchema) {
                        $usages[] = ['uri' => $document->uri, 'range' => $located->rangeOf($document, $span)];
                    }
                }
            }
        }

        return ['kind' => 'schema', 'name' => $key, 'usages' => $usages, 'taken' => []];
    }

    /**
     * What $declaration declares, as the editor calls it.
     */
    private static function kindOf(Declaration $declaration): string
    {
        return match (true) {
            $declaration->definition instanceof ConditionDefinition => 'condition',
            $declaration->definition instanceof AbilityDefinition => 'ability',
            $declaration->definition instanceof ConstantDefinition => 'constant',
            $declaration->definition instanceof RowRelationDefinition => 'row relation',
            $declaration->definition instanceof UserRelationDefinition => 'user relation',
            default => 'template',
        };
    }

    /**
     * Whether $declaration, of $kind, is declared by $member of $path. A method's
     * name is matched as PHP matches it, without regard to case.
     */
    private static function declares(Declaration $declaration, string $kind, string $path, string $member): bool
    {
        if ($declaration->file === null || $declaration->member === null) {
            return false;
        }

        $sameMember = in_array($kind, ['ability', 'constant'], true)
            ? $declaration->member === $member
            : strcasecmp($declaration->member, $member) === 0;

        return $sameMember && self::samePath($declaration->file, $path);
    }

    private static function samePath(string $a, string $b): bool
    {
        return $a === $b || (realpath($a) ?: $a) === (realpath($b) ?: $b);
    }

    /**
     * $schema's declarations of $kind, by name.
     *
     * @return array<string, Declaration>
     */
    private static function ofKind(IndexedSchema $schema, string $kind): array
    {
        return match ($kind) {
            'ability' => $schema->abilities,
            'constant' => $schema->constants,
            'condition' => $schema->conditions,
            'row relation' => $schema->rowRelations,
            'user relation' => $schema->userRelations,
            default => $schema->templates,
        };
    }
}
