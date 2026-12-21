# Run the CommunityEx demo locally

From a fresh [release ZIP](https://github.com/communityex/CommunityEx/releases/latest) or a checkout, open a terminal in the directory containing `showcase.php`. Use a development computer with 64-bit PHP 8.3 or newer. Enable PDO SQLite, mbstring, DOM, fileinfo, session, zlib, Argon2id and `proc_open` for the PHP CLI. Enable GD with PNG and JPEG support to generate the sample gallery and profile illustrations.

```sh
php showcase.php
```

Open [http://127.0.0.1:8080/](http://127.0.0.1:8080/) once PHP reports that the server has started. If the port is busy, try `php showcase.php 8091` and open [port 8091](http://127.0.0.1:8091/). The browser must use the numeric address and the same port.

1. On the home page, open **Introductions → Welcome to CommunityEx**. The discussion and the welcome guide are separate examples.
2. Sign in as **Visitor** with the temporary password printed in the terminal. Reply to a topic and follow a discussion. Use fictional details.
3. Open **Downloads** and search for **CommunityEx**. The official ZIP and checksum point to the matching release on GitHub. Three text templates demonstrate ordinary sample files. The guides explain installation and migration.
4. Try the footer theme picker. **Site default** applies Exchange. The other choices show native CommunityEx themes.
5. Press **Ctrl+C** in the terminal to stop the server. Restart the command to create another clean forum, with a new password and independent sessions.

## Try the administrator tools

For a persistent practice installation, choose **Include demo content** during [setup](README.md#install-communityex). The option starts off. The installer keeps your administrator, database, storage choice and forum title, then adds the fictional profiles, discussions, file templates and events. With GD it also generates avatars and sample albums. The starter forums and albums are public. Only your own administrator can sign in initially. Registration stays closed. The sample accounts have no email addresses or passwords.

Scripted installations can append `--with-demo` to `php console.php install EMAIL [NAME] [SITE]`. Use a new, dedicated data folder. This option uses the regular site layout and settings. Only `php showcase.php` adds the special project homepage, guides and temporary Visitor login. Installed content persists through restarts. For an import, start with an empty destination and leave demo content off.

## Where the temporary data goes

The launcher creates a random `communityex-demo-…` directory in PHP’s temporary directory. It prints the path on startup. SQLite data, local changes and sessions stay there. Only browser assets go in the temporary web root. The launcher ignores existing CommunityEx environment settings, including `CX_DATA` and database credentials. No existing forum, web directory or server database is required.

After stopping the server, you can remove the exact sample folder printed at startup. Treat it as private while it exists. Each run creates a separate copy and never reopens older ones.

## How it differs from the hosted sample

The local copy runs on loopback. It has one temporary member, closed registration and no administrator login. It omits the hosted site's network controls, public signups, visitor image uploads, special media themes and scheduled midnight reset. The project links open external websites. Creating the sample itself works offline.

Use this example only for local development. Keep the PHP development server off public networks. For a persistent forum with your own administrator, start with the [normal installer](README.md#install-communityex). For the smaller fixture that populates an existing empty installation, see the separate `php console.php demo` command.

## Recreate and verify

- [DemoSample.php](DemoSample.php) creates fictional members, conversations, events, files and optional gallery artwork. No original forum export or live credentials are needed.
- [DemoShowcase.php](DemoShowcase.php) adds public guide pages, menus and Exchange styling. [DemoRouter.php](DemoRouter.php) loads that presentation only for the local demo.
- `php showcase.php --check` creates the sample and verifies its database and static asset checksums without listening on a port. Its temporary folder is printed too.
- `php ShowcaseTests.php` runs the integration checks, including member replies, guides, release filtering and theme selection. This also needs PHP cURL and an available loopback port. It uses and removes its own temporary data.
