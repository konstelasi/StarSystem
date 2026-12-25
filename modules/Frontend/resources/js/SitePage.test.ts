// @vitest-environment page
import { router } from '@inertiajs/vue3';
import { afterEach, beforeEach, expect, test, vi } from 'vite-plus/test';
import { createApp, h, nextTick, reactive } from 'vue';
import SitePage from './SitePage.vue';

vi.mock('./LookSection.vue', () => ({ default: { render: () => null } }));

const row = {
    model_id: 3,
    path: '',
    slug_field: 'slug',
    title_field: 'title',
    list: false,
    home_slug: 'home',
    label: 'Pages',
    description_field: null,
    image_field: null,
    menu_field: null,
    order_field: null,
    order_down: false,
    hide_past: false,
};

const loadedProps = () => ({
    themes: [],
    broken: [],
    theme: null,
    defaultTheme: 'default',
    description: '',
    mostDescription: 300,
    search: true,
    assistants: true,
    business: { address: '', phone: '', email: '', hours: '', links: '' },
    contact: { page: 'contact', email: '', note: '' },
    contact_shown: true,
    mail: true,
    may_choose_recipient: true,
    logo: null,
    logo_url: null,
    color: null,
    routes: [{ ...row }],
    pages: null,
    menu: [],
    oldAddresses: '',
    models: [],
    editable: true,
    save_url: '/admin/site',
    public_access_url: null,
    guide_url: '/admin/guides/themes',
});

type Sent = Record<string, unknown>;
type Answers = {
    onSuccess: (page: unknown) => Promise<unknown>;
    onError: (errors: Record<string, string>) => void;
};

let sent: Sent;
let answers: Answers;
let close = () => {};

beforeEach(() => {
    window.HTMLElement.prototype.scrollIntoView = () => {};
    window.history.replaceState(null, '', '/admin/pages/frontend/site');
    vi.spyOn(router, 'put').mockImplementation((_url, data, options) => {
        sent = data as Sent;
        answers = options as unknown as Answers;
    });
});

afterEach(() => close());

function open(address = '') {
    window.history.replaceState(null, '', address || window.location.href);

    const props = reactive(loadedProps());
    const element = document.body.appendChild(document.createElement('div'));
    const app = createApp({ render: () => h(SitePage, props) });
    app.mount(element);
    close = () => {
        app.unmount();
        element.remove();
    };

    const save = async () => {
        element
            .querySelector('form')!
            .dispatchEvent(new window.Event('submit', { cancelable: true }));
        await nextTick();
    };

    return { props, save };
}

test('a save says what the form was loaded with and takes what the server kept', async () => {
    const { props, save } = open();
    const renamed = () => {
        props.routes = [{ ...row, home_slug: 'welcome' }];
        props.contact = { ...props.contact, page: 'reach-us' };
    };

    await save();
    expect(sent).toMatchObject({
        routes: [{ home_slug: 'home' }],
        contact: { page: 'contact' },
        was: { home: 'home', contact: 'contact' },
    });
    // A menu order nobody changed here stays as saved elsewhere.
    expect(sent).not.toHaveProperty('menu');

    // A refused save brings the new addresses, while the form keeps its own.
    renamed();
    answers.onError({ color: 'No.' });
    await save();
    expect(sent).toMatchObject({
        routes: [{ home_slug: 'home' }],
        was: { home: 'home', contact: 'contact' },
    });

    await answers.onSuccess({});
    await save();
    expect(sent).toMatchObject({
        routes: [{ home_slug: 'welcome' }],
        contact: { page: 'reach-us' },
        was: { home: 'welcome', contact: 'reach-us' },
    });
});

test('a refused save keeps its tab in the address', async () => {
    const { save } = open('/admin/pages/frontend/site#search');

    await save();
    // Inertia loads the page again without the tab in its address.
    window.history.replaceState(null, '', '/admin/pages/frontend/site');
    answers.onError({ description: 'That is too long.' });
    await nextTick();

    expect(window.location.hash).toBe('#search');
});
