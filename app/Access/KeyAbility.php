<?php

namespace App\Access;

/**
 * The permissions an API key can be given. The entry ones are given per
 * model and the file ones for the whole site.
 *
 * This is a list of what is allowed, so an ability added to StarSystem or by
 * a module never reaches a key unless it is added here. What gives power
 * over people, roles, models, the site or other keys must stay out.
 *
 * Seeing published entries only exists for keys alone, since a person who
 * sees a model's entries in the admin sees its drafts too.
 */
final class KeyAbility
{
    public const ENTRIES_VIEW_PUBLISHED = 'entries.view_published';

    /** Publishing reaches the entries these reach, and does nothing without one. */
    public const WRITING = [Ability::ENTRIES_CREATE, Ability::ENTRIES_UPDATE, Ability::ENTRIES_UPDATE_OWN];

    /**
     * @return array<string, string> Label by ability.
     */
    public static function entries(): array
    {
        return [
            Ability::ENTRIES_VIEW => 'See entries',
            self::ENTRIES_VIEW_PUBLISHED => 'See published entries',
            Ability::ENTRIES_CREATE => 'Create entries',
            Ability::ENTRIES_UPDATE => 'Edit entries',
            Ability::ENTRIES_UPDATE_OWN => 'Edit entries it created',
            Ability::ENTRIES_TRASH => 'Move entries to the trash',
            Ability::ENTRIES_TRASH_OWN => 'Move entries it created to the trash',
            Ability::ENTRIES_RESTORE => 'Restore entries from the trash',
            Ability::ENTRIES_RESTORE_OWN => 'Restore entries it created',
            Ability::ENTRIES_DELETE => 'Delete entries for good',
            Ability::ENTRIES_DELETE_OWN => 'Delete entries it created for good',
            Ability::ENTRIES_PUBLISH => 'Publish and unpublish the entries it may create or edit',
        ];
    }

    /**
     * Only what the content API has an address for.
     *
     * @return array<string, string> Label by ability.
     */
    public static function files(): array
    {
        return [
            Ability::MEDIA_VIEW => 'See files',
            Ability::MEDIA_UPLOAD => 'Upload files',
            // Renaming and moving have no address yet, so this is all it opens.
            Ability::MEDIA_UPDATE => 'Set the alt text of files',
        ];
    }

    /**
     * The narrower form of each permission that has one.
     *
     * @return array<string, string>
     */
    public static function narrower(): array
    {
        return [Ability::ENTRIES_VIEW => self::ENTRIES_VIEW_PUBLISHED, ...Ability::OWN];
    }

    /**
     * These permissions, plus seeing published entries for a key that sees
     * every entry.
     *
     * @param  list<string>  $abilities
     * @return list<string>
     */
    public static function withImplied(array $abilities): array
    {
        return in_array(Ability::ENTRIES_VIEW, $abilities, true) && ! in_array(self::ENTRIES_VIEW_PUBLISHED, $abilities, true)
            ? [...$abilities, self::ENTRIES_VIEW_PUBLISHED]
            : $abilities;
    }

    /**
     * The same permissions without what adds nothing: a narrower form beside
     * its wide one, and publishing where the key can't write.
     *
     * @param  list<string>  $abilities
     * @return list<string>
     */
    public static function tidy(array $abilities): array
    {
        foreach (self::narrower() as $wide => $narrow) {
            if (in_array($wide, $abilities, true)) {
                $abilities = array_diff($abilities, [$narrow]);
            }
        }

        if (array_intersect(self::WRITING, $abilities) === []) {
            $abilities = array_diff($abilities, [Ability::ENTRIES_PUBLISH]);
        }

        return array_values(array_unique($abilities));
    }

    /**
     * What a key with these permissions may do, one sentence each, in the
     * order the form has them.
     *
     * @param  list<string>  $abilities
     * @param  string  $model  The label of the model the entry permissions are for.
     * @return list<string>
     */
    public static function sentences(array $abilities, string $model = ''): array
    {
        $sentences = [
            Ability::ENTRIES_VIEW => "See all {$model}, drafts too",
            self::ENTRIES_VIEW_PUBLISHED => "See published {$model}",
            Ability::ENTRIES_CREATE => "Create {$model}",
            Ability::ENTRIES_UPDATE => "Edit {$model}",
            Ability::ENTRIES_UPDATE_OWN => "Edit {$model} it created",
            Ability::ENTRIES_TRASH => "Move {$model} to the trash",
            Ability::ENTRIES_TRASH_OWN => "Move {$model} it created to the trash",
            Ability::ENTRIES_RESTORE => "Restore {$model} from the trash",
            Ability::ENTRIES_RESTORE_OWN => "Restore {$model} it created",
            Ability::ENTRIES_DELETE => "Delete {$model} for good",
            Ability::ENTRIES_DELETE_OWN => "Delete {$model} it created for good",
            Ability::ENTRIES_PUBLISH => "Publish and unpublish the {$model} it may create or edit",
            ...self::files(),
        ];

        return array_values(array_intersect_key($sentences, array_flip($abilities)));
    }

    /**
     * What a person who effectively holds $held may give a key, for one
     * model or, for the file permissions, the site.
     *
     * @param  list<string>  $held
     * @return list<string>
     */
    public static function givenBy(array $held): array
    {
        return array_values(array_intersect(array_keys([...self::entries(), ...self::files()]), self::withImplied($held)));
    }

    /**
     * The label of a permission as it reads for a key, or null when a key
     * can't have it.
     */
    public static function label(string $ability): ?string
    {
        return self::entries()[$ability] ?? self::files()[$ability] ?? null;
    }
}
