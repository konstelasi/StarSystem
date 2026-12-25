# Move to another host

A StarSystem site is two things, a database and a folder of files. Move both, correct a few lines in one file and point the domain at the new host. Don't edit anything on the old site after you start, or the change stays behind.

The new host needs what the old one had, which is PHP 8.3 or newer and MySQL 8.0.13 or newer or MariaDB 10.11 or newer.

## Before you export

If the domain changes and this install serves more than one site, add the new domain to the site under **Site settings** now. Such an install answers "not found" to a domain it doesn't list.

## Move the database and the files

1. Export the whole database from the old host, for example with phpMyAdmin.
2. Copy the whole StarSystem folder. Include the hidden files, above all `.env` and `.htaccess`, and include `storage`, which holds your uploaded files. If `.env` sets `STARSYSTEM_THEMES_PATH` to a folder somewhere else, copy that folder too.
3. On the new host, make an empty database with a user, and import the export into it.
4. Upload the folder.

## Correct `.env`

Change these lines in the `.env` file on the new host. Where a value is in quotes, keep the quotes.

| Line | What to put there |
| :-- | :-- |
| `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | The new database's details |
| `APP_URL` | The site's address, such as `https://example.com` |
| `STARDUST_ARTIFACT_DIR`, `STARDUST_PID_DIR` | Delete both lines. They hold full paths on the old host, and without them StarSystem uses folders inside `storage`. |

Leave `APP_KEY` as it is. The saved mail password, the AI key and two-factor sign-in are locked with it.

If the folder `bootstrap/cache` has a file named `config.php`, delete it, or the old settings stay in use.

Your old host may have added lines of its own to the `.htaccess` files, such as one that picks the PHP version. If the new host shows a server error, remove them.

## Finish

1. Point the domain at the new host. As before, it has to open either the StarSystem folder or its `public` folder.
2. Make sure PHP can write to `storage` and `bootstrap/cache`.
3. Sign in. If the domain changed on an install with more than one site, make the new one the main domain under Site settings.
4. Set up background work again, which is what StarSystem does between visits, such as finishing imports. Your new host has to start it once a minute. The **Health** page shows the install owner the steps, the command and the secret address, all for where the site now is. Open **How it is started** if the page doesn't show them already.
5. Stay on the Health page for a few minutes and reload it. Background work runs again when it says **Working**. It may say so at first only because the old host ran it shortly before the move, so look in the list of recent runs for one started after you set it up.
