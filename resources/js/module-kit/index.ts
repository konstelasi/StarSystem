/**
 * What `@starsystem/ui` means to a module's source. A built page gets the
 * same things from `window.StarSystem`, since core's copies are the only
 * ones in the browser. Keep the exports in step with names.ts.
 */
export { Head, useForm } from '@inertiajs/vue3';
export { default as FilePicker } from '@/components/files/FilePicker.vue';
export { default as InputError } from '@/components/InputError.vue';
export { default as LeaveGuard } from '@/components/LeaveGuard.vue';
export { default as PageBody } from '@/components/PageBody.vue';
export { default as PageHeader } from '@/components/PageHeader.vue';
export { Button } from '@/components/ui/button';
export { Checkbox } from '@/components/ui/checkbox';
export { Input } from '@/components/ui/input';
export { Label } from '@/components/ui/label';
export { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';
export {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
export { Spinner } from '@/components/ui/spinner';
