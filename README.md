workbc-main
===========

This is the [WorkBC.ca](https://workbc.ca) site on Drupal.

[![Lifecycle:Maturing](https://img.shields.io/badge/Lifecycle-Maturing-007EC6)](https://github.com/bcgov/workbc-main)

# Initial setup
- Copy `.env.example` to `.env`
- Start the environment: `docker-compose up`
- Adjust folder permissions:
  - `mkdir src/private && docker-compose exec php sudo chown www-data /var/www/html/private`
  - `docker-compose exec php sudo chown www-data /var/www/html/config/sync`
- Import the init data dumps:
  - `gunzip -k -c src/scripts/workbc-init.sql.gz | docker-compose exec -T postgres psql -U workbc workbc`
  - Restore the SSOT data dump as per the [`workbc-ssot` README](https://github.com/bcgov/workbc-ssot?tab=readme-ov-file#development). Assuming your SSOT repo lives at `../workbc-ssot`:
```bash
docker-compose exec -T postgres psql --username workbc ssot < ../workbc-ssot/ssot-reset.sql \
&& gunzip -k -c ../workbc-ssot/ssot-full.sql.gz | docker-compose exec -T postgres psql --username workbc ssot \
&& docker-compose kill -s SIGUSR1 ssot
```
- Create the Solr index:
  - `docker-compose exec -u 0 solr sh -c "chown -R solr:solr /opt/solr/server/solr/workbc_dev"`
  - `docker-compose exec solr sh -c "curl -sIN 'http://localhost:8983/solr/admin/cores?action=CREATE&name=workbc_dev&configSet=workbc&instanceDir=workbc_dev'"`
  - `docker-compose exec php bash -c "drush sapi-r && drush sapi-i"`
- Edit your `hosts` file to add the following line:
```
127.0.0.1       workbc.docker.localhost
```
- Run the sync script: `docker-compose exec php scripts/sync.sh`
- Open http://workbc.docker.localhost:8000/ to view the site and login as `admin` (obtain the password from your admin or change the password using `drush upwd admin 'password'`)
- Open http://localhost:8080/ to view the SSoT API

**For Windows users**, you need a [version of Windows that is able to run Docker using Hyper-V backend](https://docs.docker.com/desktop/windows/install/), e.g. Windows 10 Pro. When running a command above in PowerShell, you may need to wrap it using `cmd /c "command"`.

# Accessing the development Job Board API through a Windows VPN VM

When the local app runs on Ubuntu but VPN access is only available in a Windows VirtualBox VM, Windows can relay HTTPS connections to `dev-api-jobboard.workbc.ca`. Only configure this if your organization's VPN policy permits forwarding access.

The connection path is:

```text
Ubuntu browser -> Windows host-only IP:443 -> Windows VPN -> dev-api-jobboard.workbc.ca:443
```

This is a TCP relay: HTTPS certificates and the API hostname remain unchanged, and TLS verification should stay enabled. Keep the Windows VM running and its VPN connected while using the API.

## Configure a VirtualBox host-only network

1. In VirtualBox 7.2 Manager, open **File > Tools > Network > Host-only Networks**, create a network, and enable its DHCP server.
2. With Windows shut down, open the VM's **Settings > Network > Adapter 2**. Enable it, select **Host-only Adapter**, choose the new interface, and check **Cable Connected**. Leave the existing internet adapter unchanged.
3. On Ubuntu, find the host address:

   ```bash
   ip -4 addr show vboxnet0
   # Alternatively:
   VBoxManage list hostonlyifs
   ```

4. Start Windows and run `ipconfig` to find the Ethernet adapter on the same subnet.

The commands below assume Ubuntu is `192.168.56.1` and Windows is `192.168.56.101`. Substitute your actual addresses. Reserve the Windows address in DHCP or otherwise keep it stable; the relay and hostname mapping depend on it.

## Configure the Windows relay

Connect the VPN and confirm the API is accessible from Windows. In **PowerShell as Administrator**, run:

```powershell
netsh interface portproxy add v4tov4 listenaddress=192.168.56.101 listenport=443 connectaddress=dev-api-jobboard.workbc.ca connectport=443

New-NetFirewallRule -DisplayName "Job Board host-only relay" -Direction Inbound -Action Allow -Protocol TCP -LocalAddress 192.168.56.101 -LocalPort 443 -RemoteAddress 192.168.56.1
```

The listener is bound to the host-only address, and the firewall rule only allows the Ubuntu host. Do not expose it on all interfaces or disable VPN protections.

## Test and configure Ubuntu hostname resolution

First test without changing hostname resolution:

```bash
curl -v --connect-to dev-api-jobboard.workbc.ca:443:192.168.56.101:443 \
  https://dev-api-jobboard.workbc.ca/api/Search/gettotaljobs
```

If it returns the job count, add the following entry to Ubuntu's `/etc/hosts` using `sudoedit /etc/hosts`:

```text
192.168.56.101 dev-api-jobboard.workbc.ca
```

Then test without `--connect-to`:

```bash
curl https://dev-api-jobboard.workbc.ca/api/Search/gettotaljobs
```

Reload http://workbc.docker.localhost:8000/. Browser requests to the API should now use the relay.

## Persistence and restarting

The Windows portproxy and firewall rules are normally saved across reboots, as is Ubuntu's `/etc/hosts` entry. However, a saved relay rule does not guarantee that its listener starts successfully.

- Keep the Windows host-only IP stable using a DHCP reservation or static address.
- Keep the Windows **IP Helper (`iphlpsvc`)** service enabled and running; portproxy depends on it.
- After restarting, start the Windows VM and connect its VPN before accessing the API.
- If the relay stops working after a restart, run these diagnostics in Windows PowerShell **before recreating the rules**:

  ```powershell
  ipconfig
  netsh interface portproxy show all
  Get-Service iphlpsvc
  netstat -ano -p tcp | findstr "192.168.56.101:443"
  Get-NetFirewallRule -DisplayName "Job Board host-only relay"
  curl.exe -v https://dev-api-jobboard.workbc.ca/api/Search/gettotaljobs
  ```

  Substitute the actual Windows host-only address in the `netstat` command. Check that the address is unchanged, the relay and firewall rules exist, IP Helper is running, the relay is listening, and Windows can reach the API over the VPN. A saved relay rule may exist without an active listener. Repeatedly creating the firewall rule can produce duplicate rules.

## Limitations and cleanup

- **CORS:** Connectivity does not bypass CORS. The API must allow the local browser origin, or an approved local same-origin proxy is needed.
- **Docker:** Ubuntu's hosts entry is not inherited by containers. If PHP or another container also calls this API, configure `extra_hosts` for that service in a local Compose override and recreate it. Verify container-to-VM connectivity separately; the firewall rule above only permits connections whose source is the Ubuntu host address.
- **VPN restrictions:** Some VPN clients block local-network or relayed connections. Consult the VPN administrator rather than disabling those protections.
- **Reconnects:** If forwarding stops after a VPN reconnect, verify Windows can still reach the API and check `netsh interface portproxy show all`. The destination's DNS address may have changed.
- **Removal:** Delete the API entry from Ubuntu's `/etc/hosts`. In an administrator PowerShell terminal, remove the relay and its firewall rule:

  ```powershell
  netsh interface portproxy delete v4tov4 listenaddress=192.168.56.101 listenport=443
  Remove-NetFirewallRule -DisplayName "Job Board host-only relay"
  ```

# Updating local dev environment from a deployment stage
You may want to get the latest data from a deployment stage (DEV, TEST or PROD). In that case, follow these steps:
- Take a full database dump: `docker-compose exec -T postgres pg_dump --clean --username workbc workbc | gzip > workbc-backup.sql.gz`
- Reset your database `docker-compose exec -T postgres psql -U workbc workbc < src/scripts/workbc-reset.sql`
- Import the init data dump `gunzip -k -c src/scripts/workbc-init.sql.gz | docker-compose exec -T postgres psql -U workbc workbc`
- Download a fresh dump from your desired stage via Backup/Migrate module at `https://<stage>.workbc.ca/admin/config/development/backup_migrate` and select Backup Source **Default Drupal Database**
- Restore the fresh dump on your local at http://workbc.docker.localhost:8000/admin/config/development/backup_migrate/restore
- Repeat the above two steps for Backup Source **Public Files Directory** in case you also need the latest files
- Run the sync script: `docker-compose exec php scripts/sync.sh`

# Installing modules
- Access the container: `docker-compose exec php bash`
- Execute the composer requires command for the module. The module project page on Drupal.org provides this command, e.g. `composer require 'drupal/devel:^4.1'`
- Enable the module using `drush en module` or via the [Drupal Admin UI](http://workbc.docker.localhost:8000/admin/modules).
- Export updated configuration to the `/var/www/html/config/sync` folder using `drush cex`

# Backup / restore
This repo includes a patched version of Backup and Migrate that supports PostgreSQL using the native `pg_dump` and `psql` tools. You can backup and restore Drupal, SSoT databases as well as Drupal public files using the module, using either the [Drupal Admin UI](http://workbc.docker.localhost:8000/admin/config/development/backup_migrate) or using `drush`:

- `drush backup_migrate:list [--files:destination_id]` to list available backup sources, destinations and optionally backup files for a given destination.
- `drush backup_migrate:backup source_id destination_id` to backup a given source (e.g. `default_db`) to a given destination (e.g. `private_files`).
- `drush backup_migrate:restore source_id destination_id file_id` to restore a given file (e.g. `backup-2023-01-03T12-02-04.sql.gz`) from a given destination (e.g. `private_files`) to a given source (e.g. `default_db`).

# Theming / styling
The [WorkBC theme](src/web/themes/custom/workbc) is a [Bootstrap 5](https://www.drupal.org/project/bootstrap5) subtheme.

## Fonts
B.C. Government digital services are expected to make use of BCSans.
See https://developer.gov.bc.ca/Typography for more details.

## Development
The `php` Docker container has `yarn`, `grunt`, and `grunt-dart-sass` set up for compilation.
You will need to `yarn install` from `src/` to install all of the dependencies first.

Once dependencies are in place:
`yarn run grunt dart-sass` will compile everything starting with the style.scss, and
`yarn run grunt watch` will start a watch on all .scss files, and compile on detecting changes.

# Testing / debugging

## Load-testing
Refer to the [`src/scripts/test`](src/scripts/test/README.md) folder for instructions on load-testing the site.

## Xdebug
The instructions here concern setting up Xdebug with Visual Studio Code. The current `docker-compose.yml` file enables Xdebug and attempts to connect the PHP container to VS Code's debugger listening on port 9003.

- Install extension [PHP Debug](https://marketplace.visualstudio.com/items?itemName=xdebug.php-debug)
- Create or edit the file `.vscode/launch.json`:
```json
{
  "version": "0.2.0",
  "configurations": [
    {
      "name": "Listen for Xdebug",
      "type": "php",
      "request": "launch",
      "port": 9003,
      "pathMappings": {
        "/var/www/html/": "${workspaceFolder}/src"
      }
    }
  ]
}
```
- Click Run > Start Debugging
- Place a breakpoint somewhere in the Drupal code

## Testing the Drupal cache
By default, caching is disabled in the local development environment. To turn it on, set
```php
const LOCAL_CACHE_ACTIVE = TRUE;
```
in the file `settings.local.php`.

# Content migration / seeding
- Content migrations are located in the [`workbc_custom.post_update.php`](src/web/modules/custom/workbc_custom/workbc_custom.post_update.php) file.
- For development purposes, the script [`reset_hook_post_update.php`](src/scripts/reset_hook_post_update.php) can be used to selectively reset migration runs in order to re-run them. Usage: `drush scr scripts/reset_hook_post_update.php -- workbc_custom`.
- Refer to the [`src/scripts/migration`](src/scripts/migration/README.md) folder for instructions on seeding content from legacy sources into this site.

# Troubleshooting
- If you notice that Search API is no longer finding results even though you rebuilt the Solr indexes, try the following:
  - `docker-compose exec php bash -c "drush scr scripts/reset_solr.php"`
  - `docker-compose exec php bash -c "drush sapi-r && drush sapi-i"`

- If you run into timeout issues while installing/unzipping PHP, try the following:
  - `docker-compose exec php composer config --global process-timeout 600`
  - `docker-compose exec php composer install --prefer-dist --no-dev`
  - There is also one instance where making sure you were logged into docker helped (`docker login` or logging in via the UI)

- In some situations `drush cim` fails. In this case, the [Drupal Admin UI](http://workbc.docker.localhost:8000/admin/config/development/configuration) should work. If errors still persist, you may need to manually enable new modules before running the configuration synchronization with `drush en module`.
