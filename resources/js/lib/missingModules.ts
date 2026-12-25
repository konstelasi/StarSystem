import { usePage } from '@inertiajs/vue3';

/**
 * The module a field type needs when that module is switched off or gone, to
 * start a sentence with. Pages with fields send the names.
 */
export function neededModule(type: string): string {
    const modules = usePage().props.missingModules as
        | Record<string, string>
        | undefined;
    const name = modules?.[type];

    return name ? `The module ${name}` : 'A module that is not here';
}
