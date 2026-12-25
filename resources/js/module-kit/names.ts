/**
 * The UI contract, what core hands to the admin pages of modules. A module's
 * page is built before core can see it, so it names the version it was built
 * against in module.json.
 *
 * Adding a name keeps the version. Removing or renaming one, or changing what
 * a component takes, raises it, and core keeps the previous version working
 * for one release.
 */
export const UI_VERSION = 1;

export const UI_NAMES = [
    'Button',
    'Checkbox',
    'FilePicker',
    'Input',
    'InputError',
    'Label',
    'LeaveGuard',
    'PageBody',
    'PageHeader',
    'RadioGroup',
    'RadioGroupItem',
    'Select',
    'SelectContent',
    'SelectItem',
    'SelectTrigger',
    'SelectValue',
    'Spinner',
] as const;

export const INERTIA_NAMES = ['Head', 'useForm'] as const;
