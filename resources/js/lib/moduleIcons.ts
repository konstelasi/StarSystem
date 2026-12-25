import {
    Activity,
    Blocks,
    FileText,
    Globe,
    Images,
    LayoutGrid,
    Puzzle,
    Settings,
    ShieldCheck,
    Users,
} from '@lucide/vue';
import type { LucideIcon } from '@lucide/vue';

/** The icons a module's manifest may name, as Manifest::PAGE_ICONS lists. */
const icons: Record<string, LucideIcon> = {
    activity: Activity,
    blocks: Blocks,
    'file-text': FileText,
    globe: Globe,
    images: Images,
    'layout-grid': LayoutGrid,
    puzzle: Puzzle,
    settings: Settings,
    'shield-check': ShieldCheck,
    users: Users,
};

export function moduleIcon(name: string): LucideIcon {
    return Object.hasOwn(icons, name) ? icons[name] : Puzzle;
}
