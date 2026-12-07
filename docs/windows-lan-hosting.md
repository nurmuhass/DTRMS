# DTRMS office LAN hosting on Windows

## Current status

The isolated Apache configuration was tested on loopback. LAN activation is pending. The office-facing address is **https://10.0.50.178:8443/** after activation and certificate trust. Use the web root URL because application links and redirects start with a slash. Ethernet is on 10.0.50.0/24 with gateway 10.0.50.1. Windows reported the Ethernet profile as Public on December 2, 2026. Request a DHCP reservation through office IT. No adapter or DNS setting was changed.

XAMPP has Apache 2.4.58, PHP 8.0.30 and MariaDB 10.4.32. DTRMS requires PHP 8.2 or later and its schema was tested on MySQL 8. The separate PHP 8.5.12 NTS runtime worked through Apache FastCGI. Use an approved, patched Apache binary before opening the LAN listener. Confirm Composer dependencies with the same PHP executable used by Apache and CLI tasks. The checkout had no vendor directory at inspection. See [Apache security fixes](https://httpd.apache.org/security/vulnerabilities_24) and [PHP Windows builds](https://www.php.net/downloads.php?os=windows).

The active development server at port 38806 used dtrms_test_demo_phml_showcase. The older preview is dtrms_test_preview. Both are on the loopback MySQL 8.4.13 listener at port 33795. The historical dtrms_local uses a different data directory and historically listened on port 33742. It was offline. XAMPP MariaDB on port 3306 serves other schemas. Confirm the historical database with the owner and provide its existing approved runtime credentials privately. Do not use preview or demo credentials for the office service.

## Network isolation and approval

Apache's existing XAMPP configuration binds ports 80 and 443 on all interfaces and serves the general htdocs tree. XAMPP MariaDB binds port 3306 on all interfaces. Existing firewall rules allow Apache and MariaDB on Public as well as other profiles. The standalone configuration imports none of the XAMPP aliases, administrative tools, or htdocs configuration. To keep the general XAMPP instance local-only, have the administrator back up its configuration, bind its existing 80 and 443 listeners to 127.0.0.1 (and optionally ::1), and validate its active VirtualHosts and dependent sites before restarting it. Configure XAMPP MariaDB's mysqld bind-address to 127.0.0.1 only after checking its dependent sites. The historical DTRMS MySQL uses its own loopback bind. Use one network-facing application port only.

Before changing firewall state, inspect and record the names and prior states of matching rules. If approved, the following disables only enabled inbound allow rules associated with the two existing XAMPP binaries. Other XAMPP apps may lose network access. Local application access uses the loopback listener.

```powershell
Get-NetFirewallApplicationFilter |
  Where-Object { $_.Program -in @('C:\xampp\apache\bin\httpd.exe','C:\xampp\mysql\bin\mysqld.exe') } |
  Get-NetFirewallRule |
  Where-Object { $_.Direction -eq 'Inbound' -and $_.Action -eq 'Allow' -and $_.Enabled -eq 'True' } |
  Select-Object Name, DisplayName, Profile
```

After saving that inventory, repeat with Disable-NetFirewallRule in place of Select-Object. Review any other broad port rules with office IT. Ask office IT to authorize Private or DomainAuthenticated classification and the permitted subnet. Windows determines DomainAuthenticated through domain authentication. Do not force that category. If office IT specifically approves changing this verified network to Private, the elevated command is:

```powershell
Set-NetConnectionProfile -InterfaceAlias Ethernet -NetworkCategory Private
```

Once the server binary, TLS certificate, network classification, and database are approved, run this elevated command, using the verified Apache executable path if it has been upgraded or moved:

```powershell
New-NetFirewallRule -Name DTRMS-LAN-HTTPS -DisplayName 'DTRMS LAN HTTPS' -Direction Inbound -Action Allow -Enabled True -Profile Domain,Private -InterfaceAlias Ethernet -Protocol TCP -LocalAddress 10.0.50.178 -LocalPort 8443 -RemoteAddress 10.0.50.0/24 -Program 'C:\xampp\apache\bin\httpd.exe' -EdgeTraversalPolicy Block
Disable-NetFirewallRule -Name DTRMS-LAN-HTTPS
```

The second command disables the rule when needed. Run it separately to withdraw access. Do not open 80, 443, 3306, 33742, 33795, or the FastCGI port for this deployment. Keep any router port forwarding absent. See [Windows firewall rule scopes](https://learn.microsoft.com/en-us/powershell/module/netsecurity/new-netfirewallrule).

## Private runtime and Apache setup

1. Prepare a private runtime directory, such as C:\DTRMS-private\runtime, outside every document root. Limit its ACL to administrators and the designated service identity. Keep separate private attachment and backup directories. Grant the PHP identity modify access to the application's storage/sessions and storage/logs and the private attachment and PHP upload-temp directories. Application source should be read-only to the service identity. Do not serve the checkout root.
2. Copy the environment template in deploy/windows to the private local-settings.inc and fill in the confirmed database name, port, existing runtime account and secret securely. Keep APP_ENV=production, APP_ALLOW_LOOPBACK_HTTP=0 and APP_TIMEZONE=Africa/Lagos. No credentials belong in public/.htaccess or command arguments. The application resolves inherited/process environment before the optional checkout .env file. Verify effective values without printing secrets. Provision only the required MySQL permissions for the runtime identity, and keep backup and migration permissions separate.
3. For the first test, create listen.inc containing only a comment and access.inc containing Require local. Supply server.crt and server.key in the runtime directory. A temporary certificate limited to localhost and 127.0.0.1 can verify loopback using curl --cacert. For staff access, use an internally trusted server certificate with the approved hostname in its SAN, or an IP SAN for 10.0.50.178 while using the IP URL. Add localhost or another approved local name to the certificate, or use a distinct certificate on the loopback vhost. Install the office CA through managed trust. Do not ask users to bypass warnings.
4. Prepare a private php.ini for the compatible NTS PHP runtime. Enable PDO MySQL, mbstring, openssl, fileinfo, gd, zip and the project's Composer platform extensions. Set date.timezone=Africa/Lagos, cgi.fix_pathinfo=0, display_errors=Off, log_errors=On, expose_php=Off, file_uploads=On, upload_max_filesize=6M and post_max_size=8M. Set a private upload temp directory. Confirm Composer's platform checks and required PDF, spreadsheet and email libraries under the same runtime. Set PHP_FCGI_MAX_REQUESTS=0 if running the standalone FastCGI process manually.
5. Validate and start the dedicated Apache instance with the commands below. It serves only public, disables directory indexes, rewrites routes to index.php, and proxies PHP to 127.0.0.1:9078. After IT approval, copy the LAN listener and scoped access template into the private files, revalidate, and restart. APP_BASE_URL should match the chosen trusted HTTPS address.

```powershell
$runtime = 'C:/DTRMS-private/runtime'
$define = 'Define DTRMS_RUNTIME_DIR "' + $runtime + '"'
$conf = 'C:/xampp/htdocs/Logbook/deploy/windows/httpd-dtrms.conf'
$httpd = 'C:/xampp/apache/bin/httpd.exe'
& $httpd -f $conf -C $define -t
```

For manual startup, first start the verified DTRMS MySQL instance with its existing data directory, loopback bind, and correct port. Never initialize it again. Then run the installed compatible php-cgi.exe in its own console with -c C:/DTRMS-private/runtime/php.ini -b 127.0.0.1:9078. Start the dedicated Apache in a separate console with the same arguments as the syntax check, omitting -t. Stop only those dedicated processes using their consoles. Restart Apache by stopping that instance, validating again, and starting it again. Leave the ordinary XAMPP control-panel Apache alone. After an approved Windows service or managed startup task is installed under a restricted identity, use its service controls. Arrange startup for MySQL and PHP FastCGI as well as Apache, and verify the listeners after reboot.

PHP keeps secure, host-only sessions with HttpOnly and SameSite=Lax, and the application enforces CSRF and role authorization. The application refuses non-HTTPS LAN requests. Store SMTP credentials in private runtime configuration if email is approved. Keep outbound mail disabled until the mail owner approves its configuration. Leave-task CLI processes need the same private DB, timezone, upload and mail settings because they do not inherit Apache SetEnv. Use the existing worker commands and an authorized Windows Task Scheduler identity if reminders are needed.

## Database, backups and recovery

Confirm DATABASE(), @@port and the engine version with a read-only connection. Compare schema_migrations version names, order and stored checksums to the release files. If any entries are pending or conflict, stop and explain the migration effects before requesting approval. Run only against the confirmed target. Backup with the matching MySQL 8 mysqldump and a dedicated approved account. Use a consistent transaction for InnoDB and include triggers, views, routines and events. Keep the SQL file, application/config snapshot and private attachments together in encrypted or ACL-restricted storage. Hash them and test-restore to a separate private MySQL instance with a new schema, then compare counts, migration history and representative data. Keep the current database intact until any restore and cutover are approved. An offline full data-directory backup needs the matching MySQL version and configuration. Do not move those files into the unrelated MariaDB data directory.

For a failed web configuration change, recover the pre-change Apache files, validate with httpd -t and restart only the affected instance. Disable the dedicated inbound rule during rollback. Restore open historical records through the verified database backup and an approved cutover plan. Do not reset, merge, or overwrite the active data as a first recovery step. See BACKUP_AND_RECOVERY.md for the existing application procedure.

## Verification and troubleshooting

- On the host check https://127.0.0.1:8443/login over trusted TLS. On a second authorized LAN computer run Test-NetConnection 10.0.50.178 -Port 8443 and open https://10.0.50.178:8443/. Verify assets, links, redirects, refresh, CSRF, secure cookies, and role scoping.
- Using authorized QA accounts, test login and logout in each role and open Staff, Supervisor, HOD, HR and Internal Control dashboards. Exercise report and leave workflows, private upload/download and DB writes against isolated test data.
- From the second computer ensure MySQL ports, FastCGI, the general XAMPP ports, phpMyAdmin and administrative paths are unavailable. Verify the same from an untrusted segment or approved guest network. A check from localhost cannot verify firewall reachability from another computer.
- For connection errors, compare netstat listeners and Test-NetConnection, verify Ethernet IPv4 and Windows profile, and inspect private Apache logs and application storage/logs/application.log. PHP gateway errors usually merit checking the loopback FastCGI process, the PHP ini and the DB connection. Log diagnostics locally and omit secrets when sharing them.
- When IT approves an official internal DNS name, publish an internal A record pointing at the reserved LAN IP. Add that authorized name to ServerName or ServerAlias, issue a certificate for it, and update APP_BASE_URL. Leave external DNS and public NAT untouched. To transfer hosting, restore to a new isolated Windows host, repeat tests, then coordinate DNS cutover and rollback with IT.

See [Apache IP-specific listeners](https://httpd.apache.org/docs/2.4/bind.html) and [Apache TLS configuration](https://httpd.apache.org/docs/2.4/mod/mod_ssl.html).
