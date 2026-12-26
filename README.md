# StarSystem

A content management system built on [StarDust](https://github.com/damarbob/stardust) and Laravel 13, made to run on ordinary shared hosting. It needs no shell access, no daemons and no queue worker. Background work, such as indexing new fields, imports, exports and clean-up, runs in short rounds. Cron starts them where the host has it and a secret URL where it doesn't, and the install owner can also start one from the Health page.

## What's here

Content starts in the **model builder**, a drag-and-drop admin page where you define a model and its fields. You can add, rename, retype, promote and demote fields, and before anything is saved you see what the save will do to existing entries. Eighteen field types ship with StarSystem (text, rich text, blocks, number, date, file, relation and more), and modules can add their own.

Each model then gets its **entries**, the content itself. Editors create and edit them in a form built from the model's fields, and the list pages through them newest first. **Make a copy** opens a new entry already filled with another one's values, and nothing is saved until you press Save. Text you typed and haven't saved stays in your browser for up to seven days, so it can be put back after a session ends or a tab closes. Signing out removes it, which matters on a shared computer, since anyone using that browser profile could otherwise read it. Deleting an entry moves it to the model's trash, where it can be restored or deleted for good. Anything left in the trash for 30 days is deleted on its own, and `STARSYSTEM_ENTRY_TRASH_DAYS` changes that.

On a public model with a published checkbox you can also tick up to 50 entries in the list and publish them or take them offline together. It asks first and says how many, and it takes the permission to publish as well as to edit. Each entry is checked and saved as on its own form, so one that can't be, such as a draft missing a required value or one that somebody changed after you opened the list, stays as it is and is named with the reason. A slow host may not get through all of them, and the ones not reached are named too.

A site shows its entries to visitors through a **theme**, a folder in `themes/` with Blade templates, a stylesheet and a `theme.json`. A plain default theme ships with StarSystem. The public pages and themes are the bundled module **Frontend**, which is turned on as StarSystem installs. On its Website page you pick the theme, give public models their addresses and, if you like, add your address, phone, email, opening hours and social profiles, which the default theme shows at the foot of each page. A logo and one main color can be set there too. A model at `blog` has its entries at `/blog/their-address` and can list them at `/blog`, and a model with no address sits right after your domain, so an About page is `/about`. The Public access page lists every model and is where one is opened to everyone, with or without an address, so a site whose entries are read by an app needs no address at all. An entry is public unless it is in the trash or, when you name a checkbox field as the published switch, that box is not ticked. Making a model public shows every field of its public entries. Rich text is cleaned of scripts before a visitor gets it, and public pages start no session and set no cookie. A theme is PHP, so themes are copied into the folder over FTP rather than installed from a page, and `STARSYSTEM_THEMES_PATH` moves that folder. An update leaves the modules and themes you added where they are.

Each public page carries a title, a description, a link preview and structured data, made from its entry, and pictures come in sizes that suit a phone. `/sitemap.xml` and `/robots.txt` are kept up to date for search engines. AI assistants can read any page as Markdown by adding `.md` to its address, and `/llms.txt` lists the pages. Two switches on the Website page, both on at first, let the owner keep the site out of search engines and stop offering Markdown.

Apps read and change content over HTTP through the **content API**, without a key for what is public and with a key for the rest. The [content API guide](docs/content-api.md) shows how, with examples to copy, and [`examples/website`](examples/website) is a small website that reads it.

An AI app such as Claude or ChatGPT can connect to a site and write drafts there for a person to publish. The [AI apps guide](docs/ai-apps.md) shows a site owner how.

Access is set per site. Each site has its own roles, each made of permissions such as seeing the files under Media or deleting entries for good, and a person holds one role on each site they belong to. Administrator, Editor and Viewer come built in, and you can add your own. A permission can apply to every model or only to chosen ones, and editing and deleting entries can be limited to a person's own. Administrators invite people by email, pause or remove them, and can require two-factor sign-in for a role. An Activity page records sign-ins, role changes and invitations, and drops rows after 365 days, which `STARSYSTEM_ACTIVITY_KEEP_DAYS` changes.

Around them sit the other parts of the admin.

- **Media** keeps each site's files in folders, with search and drag-and-drop upload. Other pages reuse its picker, the builder's file field among them. An iPhone's HEIC photo is saved as JPEG where the browser can open it, which Safari can. A JPEG photo longer than 2560 pixels on a side is made smaller in the browser before it is uploaded, and so is a JPEG or PNG over the upload limit. A picture made smaller this way no longer says where it was taken. To keep a picture at its full size, upload it as WebP, or as a PNG within the limit.
- **Modules** are plugins, installed by uploading a zip or, where you have a command line, with Composer. A module brings its own migrations and admin pages, and can add permissions for roles to be given. It attaches to StarSystem in five typed ways: [a check before an entry is saved, a listener for written entries, a guard on model changes, a new field type and a part on the dashboard, an entry list or an entry form](docs/modules.md#attach-to-starsystem). If one fails to load, StarSystem turns it off and the site keeps running. If one breaks the site in a way that can't be caught, create an empty file named `safe-mode` in `storage/`, or set `STARSYSTEM_SAFE_MODE=true`, and only the modules that ship with StarSystem load, so the public website stays up. The value `all`, in the variable or as the text in the file, stops those too. A module that ships with StarSystem is turned on as it installs, and one you add later stays off until you turn it on. Set `STARSYSTEM_ENABLE_BUNDLED=false` before installing, or pick a headless site in the installer, to run without the website side. A headless install has no Website page and no themes in use. `/` shows one plain page with the site's name and a sign-in link, and every other public address is not found.
- The **updater** checks for a new release and applies it from the admin. It downloads, verifies, swaps the files and migrates, and rolls back by itself if a step fails partway.
- **Multi-site** is off by default, so every request resolves to one site. Set `STARSYSTEM_MULTISITE=true` and each site is matched by its own domain.

## Requirements

- PHP 8.3+
- MariaDB 10.11+ or MySQL 8.0+
- Node.js (for building the front end)
- Composer

## Running it locally

```bash
composer setup   # composer install, .env, APP_KEY, migrate, npm install, npm run build
composer dev      # serves the app, queue listener and Vite dev server together
```

Then open the app in your browser. With no `.env` yet, or one with no `APP_KEY`, every request redirects to `/install`. The installer walks through requirements, database details, migrations and the first administrator, still with no shell.

## Admin pages from a module

[Build your first module](docs/modules.md) walks through one from an empty folder. A module adds pages to the admin by listing them in its `module.json`. StarSystem puts each one in the sidebar, checks who may open it, asks the module's PHP for its data and draws the module's Vue component inside the admin.

```json
{
    "assets": "dist",
    "abilities": { "view": "See the notes" },
    "ui": 1,
    "pages": [
        {
            "key": "notes",
            "title": "Notes",
            "icon": "file-text",
            "group": "Content",
            "ability": "view",
            "script": "page.js",
            "style": "page.css",
            "component": "NotesPage",
            "props": "Modules\\Notes\\NotesProps"
        }
    ]
}
```

A module can list up to 10 pages. Each one opens at `/admin/pages/<module slug>/<key>`.

| Key         | What it holds                                                                                                                                                |
| :---------- | :----------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `key`       | Lowercase words joined by hyphens, up to 32 characters, unique in the module.                                                                                |
| `title`     | Up to 60 characters.                                                                                                                                         |
| `icon`      | Optional, `puzzle` unless set. One of `globe`, `puzzle`, `file-text`, `layout-grid`, `settings`, `users`, `shield-check`, `images`, `blocks` and `activity`. |
| `group`     | Optional, the sidebar group, `Build` unless set. One of `Content`, `Build` and `System`.                                                                     |
| `ability`   | One of the module's own permissions, by its short name. Only accounts that hold it see the page.                                                             |
| `script`    | A prebuilt `.js` file inside the `assets` folder.                                                                                                            |
| `style`     | Optional, a `.css` file inside the same folder.                                                                                                              |
| `component` | The name the script exports the page under.                                                                                                                  |
| `props`     | A class in the module's namespace that implements `App\Modules\ModulePageProps` and returns the page's data.                                                 |

### The UI contract

StarSystem's stylesheet and scripts are built before your module is installed, so a page can only use what core hands to it. `ui` says which version of that set the page was built for. The current version is 1. A page built for a newer version than the install has, or for one the install no longer supports, shows a message instead of loading.

Version 1 hands over these components, on `window.StarSystem.ui`: `Button`, `Checkbox`, `FilePicker`, `Input`, `InputError`, `Label`, `PageBody`, `PageHeader`, `RadioGroup`, `RadioGroupItem`, `Select`, `SelectContent`, `SelectItem`, `SelectTrigger`, `SelectValue` and `Spinner`. `Head` and `useForm` from Inertia are on `window.StarSystem.inertia`, and Vue is on `window.StarSystem.Vue`.

A version 1 page uses no utility classes, because core's stylesheet holds only the classes core itself uses. It brings plain CSS that may use these colour variables: `--background`, `--foreground`, `--card`, `--card-foreground`, `--popover`, `--popover-foreground`, `--primary`, `--primary-foreground`, `--secondary`, `--secondary-foreground`, `--muted`, `--muted-foreground`, `--accent`, `--accent-foreground`, `--destructive`, `--destructive-foreground`, `--success`, `--warning`, `--warning-line`, `--warning-wash`, `--border`, `--hairline`, `--input`, `--ring` and `--radius`.

Adding a name to the set keeps the version. Removing or renaming a name, or changing what a component takes, raises `UI_VERSION` in `resources/js/module-kit/names.ts`, and core keeps the previous version working for one release.

A module whose pages are built with Vite can use the plugin in `resources/js/module-kit/vite.ts`, which lets the source import `vue`, `@inertiajs/vue3` and `@starsystem/ui` as usual.

## Sending mail

Mail is optional. Invitations, password-reset links and email changes use it when it's set up, and a host with no outgoing mail still works. Without it, the invitation dialog shows the link so you can pass it on yourself, and an email change takes effect at once instead of waiting for a confirmation link. StarSystem counts mail as set up once `MAIL_MAILER` is anything other than `log` or `array`. With mail set up, an account whose address was never confirmed has to open a link sent to it before it can use the admin, which only happens to an address changed while mail was off. The install owner is let in without it, since they are the one who can fix mail that doesn't arrive. Without mail nobody is asked to confirm.

Set these in `.env` to send through an SMTP server.

```dotenv
MAIL_MAILER=smtp
MAIL_SCHEME=smtps
MAIL_HOST=mail.example.com
MAIL_PORT=465
MAIL_USERNAME=hello@example.com
MAIL_PASSWORD=
MAIL_FROM_ADDRESS="hello@example.com"
MAIL_FROM_NAME="${APP_NAME}"
```

`MAIL_SCHEME=smtps` goes with port 465, where the connection is encrypted from the first byte. A host on port 587 that upgrades the connection itself takes `MAIL_SCHEME=null`. Use the login address as `MAIL_FROM_ADDRESS`, because many hosts refuse mail sent from any other.

If you forget the owner's password on an install without mail, use the owner recovery link on the "Forgot password" page. It asks you to put a file in `storage/app` on the host.

## Behind a proxy

A CDN such as Cloudflare, or a load balancer, sits between visitors and StarSystem. Every request then seems to come from the proxy, so all visitors share one limit on the contact form, the sign-in and the API, and the activity log shows the proxy's address.

Name the proxy in `.env`, by address or by range, separated by commas. Cloudflare publishes its ranges at <https://www.cloudflare.com/ips/>.

```dotenv
TRUSTED_PROXIES=10.0.0.1,192.168.0.0/24
```

StarSystem takes the visitor's address from the `X-Forwarded-For` header of the proxies you name, and nothing else. The site's host name and `https` still come from the request itself. Name no proxy you don't use, and never a range that holds your visitors, because whoever is named can claim to be anyone. The Health page tells the install owner when a request arrives through a proxy that isn't named.

## Testing and checks

The suite needs a real MariaDB or MySQL server. `phpunit.xml` points at MariaDB on `127.0.0.1:33110` by default, and overriding the port runs the same suite against MySQL.

```bash
composer ci:check              # lint check, types, front-end tests, the full suite (MariaDB)
php artisan test                # just the suite
DB_PORT=33080 php artisan test  # the same suite against MySQL
```

`composer lint` formats PHP with [Pint](https://laravel.com/docs/pint). `npm run check` formats and lints the front end, and `npm run test` runs its tests.

## Releasing

`build/release.php` packages one commit into a zip a shared-host owner can upload. The zip holds `vendor/` installed with `--no-dev` and the built front end, and the script writes a `release.json` feed entry with the version, the zip's URL and its checksum. Pushing a `v*` tag that matches `VERSION` builds it and publishes it as a GitHub release through `.github/workflows/release.yml`.

The `release.json` is signed with an Ed25519 key, and an install refuses a feed that isn't, so someone who replaces the feed can't hand it a different zip. The public half of the key is `FeedSignature::PUBLIC_KEY` in `app/Update/FeedSignature.php`. The secret half is the repository secret `STARSYSTEM_RELEASE_KEY`, which the release workflow passes to `build/release.php`, and the build stops without it. The build keeps the secret from `composer install`, so no dependency's script can read it. `--unsigned` makes a local test build that no install will accept.

A signature shows who made a feed, not that it is current. Each install keeps the newest signed release it has seen in `storage/app/update-feed-seen.json`. When the feed later offers an older release, the Updates page keeps offering the newer one and warns that the feed looks out of date. For this to work, never delete a published release to withdraw it, because every install that saw it would then warn for good. Publish a newer release instead, and publish releases in version order. The release workflow leaves GitHub's default for the "latest" address, which weighs the version number as well as the date, so an older line's backport should not take over. If one is ever needed, add `--latest=false` to `gh release create` in `release.yml` first.

To make a new key pair, run this from the repository root. It prints the secret and then the public key.

```sh
php -r 'require "vendor/autoload.php"; $k = sodium_crypto_sign_keypair(); echo base64_encode(sodium_crypto_sign_secretkey($k)), PHP_EOL, base64_encode(sodium_crypto_sign_publickey($k)), PHP_EOL;'
```

To change the key, publish a release signed with the old key that carries the new public key, then replace the secret. An install that updates to that release checks the next feed with the new key. A copy of StarSystem that publishes its own releases puts its own public key in `FeedSignature::PUBLIC_KEY`, so every release it ships already carries it. An install that follows some other feed sets `STARSYSTEM_UPDATE_FEED` and `STARSYSTEM_UPDATE_KEY` in its `.env`.
