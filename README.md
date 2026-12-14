# Pelican Modpack Manager

Browse, install, update and switch Minecraft modpacks directly from the Pelican server panel.

Supports **CurseForge, Modrinth, FTB and ATLauncher**, with automatic handling for **Forge, NeoForge, Fabric and Quilt**. If the server does not already have the loader egg a selected pack needs, Modpack Manager can pull the current official egg from Pelican's `pelican-eggs/minecraft` repository, switch the server to it, configure the loader/Minecraft/Java settings, install the runtime and prepare the pack automatically.

The browser also includes descriptions, galleries, project links, pagination, multi-loader/category filters, provider-failure recovery and a final install confirmation. Individual **Mods / Plugins** have the same description/gallery/project-link and paging/filter experience. Plugins can also be installed from **SpigotMC** (via the Spiget mirror; latest free, SpigotMC-hosted jar only) and **PaperMC Hangar**.

When switching packs, Modpack Manager can back up the server, clean files from the old pack, preserve player/admin data and safe server settings, optionally keep or delete the existing world, and avoid carrying old world-generation settings into the new pack. Successful installs can also use the modpack artwork as the Pelican server icon.

For the complete 1.6.9 change list and implementation details, see `NOTES.md`.

## Hardened defaults (lerndmina fork, branch `handy-hardening`)

This fork makes the plugin safe to hand to a server owner the panel admin does not fully trust. Every change is its own commit so it can be offered upstream.

| Area | Behaviour | Setting (`.env`) |
| --- | --- | --- |
| Egg switching | **Off unless the admin turns it off explicitly.** While off, no path imports eggs from GitHub, edits eggs or install scripts, or changes a server's egg, startup command, image or variables. | `MODPACK_MANAGER_DISABLE_EGG_SWITCHING=false` enables switching (default: disabled) |
| Sources | Only Modrinth and CurseForge are on by default; FTB, ATLauncher, SpigotMC and Hangar are off. CurseForge also stays hidden until an API key is set; the key never leaves the panel. | `MODPACK_MANAGER_PROVIDER_<NAME>=true/false` (`MODRINTH`, `CURSEFORGE`, `FTB`, `ATLAUNCHER`, `SPIGOT`, `HANGAR`) |
| Panel-side fetches | Each source may only reach its own hosts, over https, with no redirect to another host. IP literals and private, loopback, link-local, CGNAT and metadata addresses are refused after DNS resolution. Size and time limits apply. | — |
| Server-side downloads | Every URL handed to Wings is checked against the source's download allowlist, and every target path must stay inside the server. | — |
| Server stop | An install stops the server first (graceful stop, up to 3 minutes) and re-checks between steps. If something fails after files changed, the message says so and names the backup to restore. | — |
| Install limits | Stored in the database, per server: one install at a time, 10 minutes between installs, 5 per 24 hours (0 turns a limit off). The refusal says when the next install is allowed. | `MODPACK_MANAGER_INSTALL_COOLDOWN_MINUTES`, `MODPACK_MANAGER_INSTALL_DAILY_LIMIT` |
| Permissions | The pages need `settings.reinstall` (re-checked on every request). Installing also needs `file.create` + `file.update`; wiping files or the world needs `file.delete`; backups need the backup permissions. | — |
| Worlds | Kept unless "Delete world" is ticked; pack files are never written into an existing world. The confirmation lists exactly what will be deleted. | — |
| Disk | A pack whose declared size exceeds the server's disk limit is refused; the log warns when it probably will not fit the free space. | — |

After updating, run the plugin migration (`php artisan migrate`) so the install-limit table exists, and keep a queue worker running (`php artisan queue:work`): installs run as queued jobs.

> If the panel behaves unexpectedly after installing/updating the plugin, restart the Pelican queue worker. Example on Ubuntu: `sudo systemctl restart pelican-queue`

Docker-deployed Pelican panels may not support plugins in the same way as a normal panel installation.
