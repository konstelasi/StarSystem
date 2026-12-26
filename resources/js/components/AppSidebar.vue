<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import {
    Activity,
    Blocks,
    Bot,
    Download,
    Eye,
    FileInput,
    FileText,
    History,
    Images,
    KeyRound,
    LayoutGrid,
    Mail,
    MonitorPlay,
    Puzzle,
    ScrollText,
    Settings,
    ShieldCheck,
    Sparkles,
    UserCog,
    Users,
    Webhook,
} from '@lucide/vue';
import { computed } from 'vue';
import AppLogo from '@/components/AppLogo.vue';
import NavMain from '@/components/NavMain.vue';
import NavUser from '@/components/NavUser.vue';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { useAbilities } from '@/composables/useAbilities';
import { mergeModulePages } from '@/lib/modulePages';
import { dashboard } from '@/routes';
import {
    accounts,
    activity,
    files,
    health,
    installLog,
    mail,
    updates,
} from '@/routes/admin';
import { show as aiHelp } from '@/routes/admin/ai';
import { index as aiApps } from '@/routes/admin/ai-apps';
import { index as imports } from '@/routes/admin/import';
import { index as keys } from '@/routes/admin/keys';
import { index as models } from '@/routes/admin/models';
import { index as entries } from '@/routes/admin/models/entries';
import { index as modules } from '@/routes/admin/modules';
import { edit as previewAddress } from '@/routes/admin/preview-address';
import { index as publicAccess } from '@/routes/admin/public-access';
import { index as roles } from '@/routes/admin/roles';
import { edit as siteSettings } from '@/routes/admin/site-settings';
import { index as users } from '@/routes/admin/users';
import { index as webhooks } from '@/routes/admin/webhooks';
import type { ModulePageNav, NavGroup, NavItem } from '@/types';

type NavModel = { id: number; label: string; group: string | null };

const page = usePage();
const { can, installOwner } = useAbilities();

/** A model's entries pages (list, trash, new, edit) all keep it active. */
const modelItem = (model: NavModel): NavItem => ({
    title: model.label,
    href: entries(model.id),
    icon: FileText,
    matchPrefix: true,
});

/** The models list and the builder, but not a model's entries. */
const isModelsPage = (path: string) =>
    path.startsWith(models().url) && !/\/entries(\/|$)/.test(path);

const groups = computed<NavGroup[]>(() => {
    // The server lists only the models this account may view.
    const navModels = (page.props.navModels as NavModel[] | undefined) ?? [];
    const named = new Map<string, NavItem[]>();

    for (const model of navModels) {
        if (model.group !== null) {
            named.set(model.group, [
                ...(named.get(model.group) ?? []),
                modelItem(model),
            ]);
        }
    }

    const all: NavGroup[] = [
        {
            items: [
                { title: 'Dashboard', href: dashboard(), icon: LayoutGrid },
            ],
        },
        {
            label: 'Content',
            items: [
                ...navModels
                    .filter((model) => model.group === null)
                    .map(modelItem),
                {
                    title: 'Media',
                    href: files(),
                    icon: Images,
                    ability: 'media.view',
                },
            ],
        },
        ...[...named]
            .sort(([a], [b]) => a.localeCompare(b))
            .map(([label, items]) => ({ label, items })),
        {
            label: 'Build',
            items: [
                {
                    title: 'Models',
                    href: models(),
                    icon: Blocks,
                    activeWhen: isModelsPage,
                    ability: 'models.view',
                },
                {
                    title: 'Public access',
                    href: publicAccess(),
                    icon: Eye,
                    ability: 'public_access.view',
                },
                {
                    title: 'Import',
                    href: imports(),
                    icon: FileInput,
                    ability: 'import.run',
                    matchPrefix: true,
                },
                {
                    title: 'Modules',
                    href: modules(),
                    icon: Puzzle,
                    ownerOnly: true,
                    matchPrefix: true,
                },
            ],
        },
        {
            label: 'People',
            items: [
                {
                    title: 'Users',
                    href: users(),
                    icon: Users,
                    ability: 'users.view',
                    matchPrefix: true,
                },
                {
                    title: 'Roles',
                    href: roles(),
                    icon: ShieldCheck,
                    ability: 'roles.view',
                    matchPrefix: true,
                },
                {
                    title: 'Accounts',
                    href: accounts(),
                    icon: UserCog,
                    ownerOnly: true,
                },
            ],
        },
        {
            label: 'Connections',
            items: [
                {
                    title: 'API keys',
                    href: keys(),
                    icon: KeyRound,
                    ability: 'keys.view',
                    matchPrefix: true,
                },
                {
                    title: 'AI apps',
                    href: aiApps(),
                    icon: Bot,
                    ability: 'keys.view',
                },
                {
                    title: 'Webhooks',
                    href: webhooks(),
                    icon: Webhook,
                    ability: 'keys.view',
                },
                {
                    title: 'Preview address',
                    href: previewAddress(),
                    icon: MonitorPlay,
                    ability: 'keys.view',
                },
                {
                    title: 'AI help',
                    href: aiHelp(),
                    icon: Sparkles,
                    ability: 'ai.manage',
                },
            ],
        },
        {
            label: 'System',
            items: [
                {
                    title: 'Site settings',
                    href: siteSettings(),
                    icon: Settings,
                    ability: 'site.view',
                },
                {
                    title: 'Mail',
                    href: mail(),
                    icon: Mail,
                    ownerOnly: true,
                },
                {
                    title: 'Activity',
                    href: activity(),
                    icon: ScrollText,
                    ability: 'activity.view',
                },
                {
                    title: 'Install log',
                    href: installLog(),
                    icon: History,
                    ownerOnly: true,
                },
                {
                    title: 'Health',
                    href: health(),
                    icon: Activity,
                    ability: 'health.view',
                },
                {
                    title: 'Updates',
                    href: updates(),
                    icon: Download,
                    ownerOnly: true,
                },
            ],
        },
    ];

    // What the account can't use stays out, and a group left empty goes
    // with it.
    const modulePages =
        (page.props.modulePages as ModulePageNav[] | undefined) ?? [];

    return mergeModulePages(all, modulePages)
        .map((group) => ({
            ...group,
            items: group.items.filter(
                (item) =>
                    (item.ability === undefined || can(item.ability)) &&
                    (!item.ownerOnly || installOwner.value),
            ),
        }))
        .filter((group) => group.items.length > 0);
});
</script>

<template>
    <Sidebar collapsible="icon" variant="sidebar">
        <SidebarHeader class="h-14 shrink-0 justify-center py-0">
            <SidebarMenu>
                <SidebarMenuItem>
                    <SidebarMenuButton
                        size="lg"
                        as-child
                        class="group-data-[collapsible=icon]:justify-center"
                    >
                        <Link :href="dashboard()">
                            <AppLogo />
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarHeader>

        <SidebarContent>
            <NavMain :groups="groups" />
        </SidebarContent>

        <SidebarFooter>
            <NavUser />
        </SidebarFooter>
    </Sidebar>
    <slot />
</template>
