<?php

/*
|--------------------------------------------------------------------------
| Guide Copy
|--------------------------------------------------------------------------
|
| Help drawer content opened from the guide triggers, grouped by feature
| area. Read at runtime as aeris-copy.guides.*. Applications may publish
| this file (php artisan vendor:publish --tag=aeris-guides-copy) and
| override individual keys; values are plain text and :placeholders must
| remain unchanged.
|
*/

return [
    'customer-portals' => [
        'stripe' => 'Connect a Stripe account and configure the listed webhook events. A fresh worker capacity hold is required before checkout. Run the Laravel scheduler continuously to expire abandoned sessions and retry releases. Paid failures remain visible for operator recovery or refund; never treat the browser return as proof of payment.',
        'ssh' => 'Only operators can allow customer SSH. Owners and assigned site administrators can manage their own public keys for Development; readers cannot. Worker reconciliation may take time. If a warning says revocation is pending, access may still be active.',
    ],
    'cloudflare' => [
        'integration' => [
            'account' => [
                'p-enter-your-account-credentials-test-access-to' => 'Enter your account credentials, test access to both services, then connect.',
                'p-paste-the-api-token-itself-not-its' => 'Paste the API token itself, not its ID. Credentials are encrypted and never displayed. Disconnect before changing the account or token.',
                'p-enable-r2-on-the-account-first-scope' => 'Enable R2 on the account first. Scope the API token to your account and selected zone, with these permissions:',
                'li-account-cloudflare-tunnel-edit-or-cloudflare-one' => 'Account → Cloudflare Tunnel → Edit (or Cloudflare One Connector: cloudflared → Edit).',
                'li-account-workers-r2-storage-edit' => 'Account → Workers R2 Storage → Edit.',
                'li-account-email-sending-edit' => 'For alert or customer emails: Account → Email Sending → Edit.',
                'li-zone-zone-read-and-zone-dns-edit' => 'Zone → Zone → Read and Zone → DNS → Edit.',
                'li-for-customer-owned-domains-zone-ssl-and' => 'For customer-owned domains: Zone → SSL and Certificates → Edit.',
                'p-the-connection-test-checks-tunnel-and-r2' => 'The connection test checks tunnel and R2 account access without changing Cloudflare. Zone access is checked when saving a Zone ID; tunnel and DNS write permissions are checked when those operations run.',
            ],
            'domains' => [
                'p-give-sites-public-vanity-addresses-and-route' => 'Give sites public vanity addresses and route traffic securely to their workers. Test and save this configuration before enabling the service.',
                'p-vanity-hostname-format' => 'When enabled, new local and organization sites receive vanity domains directly under the selected zone. For a site named theme in example.com, development uses theme-dev.example.com, staging uses theme-stage.example.com, and production uses theme.example.com.',
                'p-vanity-certificate-coverage' => 'Vanity hostnames are a single label beneath the selected zone, so Cloudflare Universal SSL can cover them without Advanced Certificate Manager. Universal SSL must be enabled and its certificate active. Existing site addresses are retained until explicitly changed.',
                'li-in-cloudflare-select-the-account-and-website' => 'In Cloudflare, select the account and website (zone) you want to use. Copy the Account ID and Zone ID from the API section of the website\'s Overview page.',
                'li-create-an-account-api-token-under-manage' => 'Create an account API token under Manage account → Account API tokens, or a custom user token under My Profile → API Tokens. Restrict it to the selected account and zone with Cloudflare Tunnel Edit, DNS Edit, and Zone Read. Cloudflare One Connector: cloudflared Edit or Cloudflare One Connectors Edit are alternatives to Cloudflare Tunnel Edit. Connectivity Directory is a different permission.',
                'li-for-customer-owned-domains-add-zone-ssl' => 'For customer-owned domains, add Zone → SSL and Certificates → Edit. Enable Cloudflare for SaaS on the zone and configure its proxied fallback origin in Cloudflare. Prepare a site with a vanity route first, then configure the custom hostname separately. Customer domains need not be within the selected zone.',
                'li-aeris-selects-a-custom-origin-for-each' => 'Aeris selects a custom origin for each site; matching Cloudflare Worker routes such as',
                'li-can-intercept-requests-before-that-origin-is' => 'can intercept requests before that origin is used. Customers must publish the supplied validation records and update their own DNS.',
                'li-verify-zone-id' => 'Connect your account, enter the Zone ID, then test and save configuration. The zone must belong to the connected account and be reachable with its token. Its verified name determines all new vanity hostnames.',
                'li-install-cloudflared-on-each-worker-once-aeris' => 'Install cloudflared on each worker once. Aeris creates and starts managed tunnels as needed for vanity sites; manual tunnel creation is not required.',
                'li-after-zone-verification-enable-domains-and-tunnel' => 'After zone verification, enable domains and tunnel provisioning and save domains settings.',
            ],
            'email' => [
                'help' => 'Enabling checks the saved API token using Cloudflare SMTP authentication without sending a message. The token needs Email Sending: Edit. Onboard the sender domain in Cloudflare Email Sending for this account; authentication alone does not verify the domain or recipient eligibility. Cloudflare plan limits apply.',
            ],
            'overview' => [
                'p-use-cloudflare-for-site-domains-backup-storage' => 'Use Cloudflare for site domains, backup storage, alert emails and customer notifications. These features can be enabled independently.',
                'p-test-the-account-connection-first-then-test' => 'Test the account connection first, then configure each service. Enabling email checks token authentication without sending a message; each sender domain must also be set up in Cloudflare.',
            ],
            'storage' => [
                'p-choose-where-new-backups-are-stored-for' => 'Choose the default storage location for future site selections. Existing sites with a saved location keep it, and existing backups stay in their original location. Legacy sites without a saved location use the current default.',
                'li-enable-r2-in-the-connected-cloudflare-account' => 'Enable R2 in the connected Cloudflare account. No domain, Zone ID or tunnel is required. The account token needs Workers R2 Storage Read to inspect bucket privacy and Write to create buckets.',
                'li-enter-a-private-bucket-name-testing-uses' => 'Enter a private bucket name. Testing uses an existing bucket or creates it only if Cloudflare confirms it is missing. Permission and connection errors never trigger creation. Keep public development URLs and custom-domain access disabled.',
                'li-for-a-new-bucket-test-with-its' => 'For a new bucket, test with its name first to create it. Then generate bucket-scoped Object Read & Write keys in Cloudflare R2 and test again.',
                'p-access-key-format' => 'Use Access Key ID (32 hexadecimal characters) and Secret Access Key (64 hexadecimal characters). Do not use the separate Token Value. Cloudflare shows the secret only when creating the keys; create replacement credentials if it was not saved.',
                'li-paste-the-separate-s3-compatible-access-key' => 'Paste the separate S3-compatible access key ID and secret access key, not the account API token. Leave both blank to retain saved keys for this bucket.',
                'li-test-and-save-configuration-this-checks-a' => 'Test and save each bucket separately. This checks a temporary private upload, read and removal before saving. Adding a bucket does not change the default, and a new service remains disabled until you enable it.',
                'li-enable-r2-select-it-for-new-backups' => 'Enable R2 and choose Aeris or a verified bucket as the default for future site selections and customer purchases, then save storage settings.',
                'p-aeris-storage-driver-uses-the-laravel-disk' => 'Aeris Storage Driver uses the configured Laravel disk. Before disabling R2, change any sites assigned to R2 to another location. Existing R2 backups remain available using their saved bucket and credentials.',
                'p-changing-buckets-only-affects-new-backups-keep' => 'Changing the default does not change existing sites with a saved location. Keep access to old buckets so previous backups can still be restored or deleted. Changing a bucket\'s access keys updates access to its existing backups too. Do not expose backup buckets through public Workers or other services.',
            ],
            'tunnels' => [
                'p-automatic-vanity-sites-use-a-separate-managed' => 'Automatic vanity sites use a separate managed tunnel on each worker. Install cloudflared on the worker first; Aeris creates and starts the tunnel when needed. Existing manually configured tunnels are not imported or replaced.',
            ],
            'workers' => [
                'p-install' => 'Install',
                'p-on-the-worker-host-then-test-compatibility' => 'on the worker host, then test compatibility. Creating a managed tunnel does not install cloudflared. Compatible workers can receive a managed tunnel here or automatically when their first vanity site is created.',
                'p-checks-are-saved-against-each-worker-results' => 'Checks are saved against each worker; results older than five minutes need retesting. Compatibility does not verify public DNS, certificates or account permissions. Enable Domains & Tunnels before setting up tunnels.',
            ],
        ],
        'worker-routing' => [
            'policy' => 'Workers default to local-only addressing. After connecting Cloudflare and enabling Domains & Tunnels, test a worker and select Cloudflare to set up or verify its managed tunnel. New environments then always receive vanity addresses; an organization can connect a verified custom domain and change its site address later.',
            'existing' => 'Changing a worker setting never rewrites existing addresses. A local-only worker does not need cloudflared. Cloudflare readiness requires a recent compatible-worker check and a running connector for the correct managed tunnel, account and zone; compatibility alone is not readiness.',
            'deprovisioning' => 'To retire Cloudflare on a worker, first move or delete the sites and environments using its public addresses. Deletion removes their managed hostnames, DNS and tunnel routes automatically. The shared worker tunnel remains until explicitly removed after all dependencies are gone. Customer-managed DNS and organization domain verification are not deleted.',
        ],
        'status' => [
            'overview' => [
                'p-read-the-status-of-an-existing-cloudflare' => 'Read the status of an existing Cloudflare for SaaS hostname or Tunnel. This does not create resources, verify DNS or configure routing.',
                'p-these-statuses-do-not-prove-that-dns' => 'These statuses do not prove that DNS, ingress, or the correct site route is ready.',
            ],
        ],
    ],
    'integrations' => [
        'overview' => [
            'overview' => [
                'p-optional-services-used-by-this-portal-site' => 'Optional services used by Aeris. Site hosting and SSH do not require Cloudflare.',
            ],
        ],
    ],
    'workers' => [
        'installer' => [
            'setup' => [
                'p-build-a-private-installer-from-a-published' => 'Build a private installer from a published aeris-worker version tag. The worker is registered only after a successful build. Installation does not contact Aeris; Aeris must be able to reach the worker\'s HTTPS API.',
                'p-the-build-runs-on-the-worker-bundles' => 'The build runs on the worker-bundles queue; the next page checks its status. Ready downloads expire after 15 minutes and can be claimed only once. Server and Aeris client certificates are valid for 825 days; renew them from the worker details page.',
                'p-an-interrupted-download-leaves-an-unverified-connection' => 'An interrupted download leaves an unverified connection: remove that unused connection and rebuild under a new name.',
                'p-the-certificate-matches-the-worker-url-s' => 'The certificate matches the worker URL\'s hostname or IP. The bundle listens on 0.0.0.0 at this port (443 if omitted). Ports below 1024 may require elevated privileges.',
            ],
        ],
        'connection' => [
            'connection' => [
                'p-workers-require-https-in-hosted-mode-their' => 'Workers require HTTPS in hosted mode. Their API token is encrypted and never displayed after saving. Bundles generate private per-worker mTLS credentials; separately registered workers use system TLS trust.',
                'p-the-server-label-is-supplied-by-the' => 'The server label is a name you provide, not a verified server identity.',
                'p-tags-are-comma-separated-labels-such-as' => 'Tags are comma-separated labels, such as shared, dedicated, uk. Tags do not allocate workers or enforce isolation.',
                'p-leave-the-token-blank-to-keep-it' => 'Leave the token blank to keep it. A new token is required if the URL changes.',
                'p-the-api-token-must-contain-at-least' => 'The API token must contain at least 32 characters.',
            ],
        ],
        'overview' => [
            'overview' => [
                'p-worker-status-is-checked-automatically-in-the' => 'Worker status is checked automatically in the background. This list refreshes each minute while visible. Select a worker for connection details, Cloudflare or updates.',
                'p-registration-alone-does-not-establish-connectivity-checks' => 'Registration alone does not establish connectivity; checks older than five minutes are unknown. If checks stop, inspect the scheduler and queue backlog.',
            ],
        ],
        'detail' => [
            'status' => [
                'p-test-the-connection-to-refresh-the-worker' => 'Test the connection to refresh the worker\'s observed status and installed version. Registration alone does not prove that the worker is reachable.',
                'p-server-labels-and-tags-describe-the-connection' => 'Server labels and tags describe the connection but do not verify a server\'s identity or enforce isolation.',
            ],
            'tunnel' => [
                'p-this-reservation-alone-does-not-configure-a' => 'This reservation alone does not configure a connector, DNS or routing and does not establish worker connectivity. Automatically managed site tunnels are shown in the Cloudflare integration.',
            ],
            'updates' => [
                'p-refresh-status-before-checking-for-updates-older' => 'Refresh status before checking for updates.',
                'p-remote-updates-require-a-known-running-version' => 'Remote updates require a known running version and an available compatible release. The worker may restart and temporarily go offline; back up its data before updating.',
            ],
        ],
    ],
    'settings' => [
        'portal' => [
            'branding' => [
                'p-personalize-the-name-and-logo-shown' => 'Personalize the name and logo shown in Aeris. Each person can switch between light and dark themes from the header.',
                'p-the-support-email-is-shown-when-users' => 'The support email is shown when users need help with an error. Leave blank to hide the contact link.',
                'p-the-support-link-is-a-help-desk' => 'The support link is a help desk or support page, starting with https:// or http://. Supply either contact, both, or neither.',
                'p-logos-can-be-png-jpeg-or-webp' => 'Logos can be PNG, JPEG or WebP, up to 2 MB and 4096 × 4096 pixels. Your logo is also used as the browser favicon.',
                'a-open-the-portal-setup-guide' => 'Open the Aeris setup guide',
            ],
            'features' => [
                'h3-organization-management' => 'Organization management',
                'p-allows-management-users-to-create-organization-records' => 'Allows users to create organization records.',
                'h3-local-site-creation' => 'Local site creation',
                'p-allow-portal-users-to-create-sites-outside' => 'Allow users to create sites outside organizations. Disabling this hides creation controls and unused local-site navigation; existing local sites remain manageable. Organization site creation is unchanged.',
                'p-use-environment-default-follows-the-operator-s' => 'Use environment default follows the configured value instead of saving an explicit enabled or disabled choice.',
            ],
        ],
    ],
    'backups' => [
        'overview' => [
            'overview' => [
                'p-your-saved-backups-including-those-from-deleted' => 'Your saved backups, including those from deleted sites.',
                'p-restore-a-backup-from-its-site-page' => 'Restore a backup from its site page. Backups from removed sites remain available for safekeeping and deletion.',
            ],
        ],
    ],
    'site-environments' => [
        'theme-editor' => [
            'overview' => [
                'heading' => 'Theme editing',
                'changes-you-save-appear-directly-in' => 'Changes you save appear directly in',
                'development' => '/ Development',
                'other-environments-are-not-changed' => '. Other environments are not changed.',
                'when-you-are-ready-to-share-your-changes-close-editing-here-and-use' => 'When you are ready to share your changes, close editing here and use',
                'environment-sync' => 'Environment sync',
                'to-copy-the-theme-to-another-environment-close-editing-before-backups-or' => 'to copy the theme to another environment. Close editing before backups or other site operations too.',
            ],
            'automatic-closing' => [
                'editing-closes-after-value-minutes-without-activity-in-either-editor-we' => 'Browser editing and SSH each close after :value minutes without activity, independently. We warn you before disconnecting. Closing a window alone does not immediately close access.',
            ],
            'browser' => [
                'heading' => 'Browser editor',
                'open-your-theme-in-an-online-editor-no-installation-or-connection-setup' => 'Open your theme in an online editor. No installation or connection setup is needed.',
                'opens-in-a-new-tab-the-first-launch-may-take-a-few-minutes' => 'Opens in a new tab. The first launch may take a few minutes.',
            ],
            'connection' => [
                'heading' => 'Development SSH',
                'native-description' => 'Use any ordinary SSH client. Cloudflare integration and an operator-configured reachable SSH address are required; no Cloudflare client or login is needed.',
                'native-keys' => 'Paste public keys or upload .pub files and enable SSH access. Keep private keys on your own computer.',
                'native-connect' => 'Use the displayed SSH hostname, port and username. Add -i with your private key path if it is not a default SSH identity. The workspace contains only this environment’s WordPress document root, including wp-content.',
                'native-config' => 'You can download connection settings and the trusted server key into ~/.ssh, then add Include <downloaded-name>.conf to ~/.ssh/config. Keep strict host-key verification enabled. VS Code Remote - SSH can also use these ordinary SSH settings.',
                'native-idle' => 'SSH closes after 30 idle minutes, independently of browser editing. Terminal and VS Code activity extend access; network keepalives and SFTP traffic alone do not. Disable SSH before backups, sync or other data operations.',
                'use-the-vs-code-app-on-your-computer-to-edit-the-same-theme-with-its-ter' => 'Use the VS Code app on your computer to edit the same theme, with its terminal and Git tools.',
                'install' => 'Install',
                'vs-code' => 'VS Code',
                'and-its' => 'and its',
                'remote-ssh-extension' => 'Remote - SSH extension',
                'connect-your-computer-using-its-public-key-this-is-the-file-named' => 'Connect your computer using its public key. This is the file named',
                'id-ed25519-pub' => 'id_ed25519.pub',
                'in-your-home-folder-s' => 'in your home folder\'s',
                'ssh' => '.ssh',
                'folder-reconnect-here-each-time-you-reopen-editing-the-connection-files' => 'folder. Reconnect here each time you reopen editing; the connection files only need setting up once.',
                'if-you-do-not-have-a-public-key-open-terminal-macos-linux-or-powershell' => 'If you do not have a public key, open Terminal (macOS/Linux) or PowerShell (Windows), run',
                'ssh-keygen-t-ed25519' => 'ssh-keygen -t ed25519',
                'and-follow-its-prompts-keep-the-suggested-file-location-and-choose-a-pas' => 'and follow its prompts. Keep the suggested file location and choose a passphrase. Then select the new',
                'file' => 'file.',
                'download' => 'Download',
                'connection-settings' => 'connection settings',
                'and-the' => 'and the',
                'trusted-server-key' => 'trusted server key',
                'put-both-files-in-your-home-folder-s' => '. Put both files in your home folder\'s',
                'folder' => 'folder.',
                'in-vs-code-open-the-command-palette-and-choose' => 'In VS Code, open the command palette and choose',
                'remote-ssh-open-ssh-configuration-file' => 'Remote-SSH: Open SSH Configuration File',
                'choose-the-file-in-your-home-folder-and-add-this-line' => '. Choose the file in your home folder and add this line:',
                'include-value-conf' => 'Include :value.conf',
                'confirm-that-the-files-are-installed-then-use' => 'Confirm that the files are installed, then use',
                'open-theme-in-vs-code' => 'Open theme in VS Code',
                'enter-your-key-s-passphrase-on-your-computer-if-prompted' => '. Enter your key\'s passphrase on your computer if prompted.',
                'after-connecting-connection-files-and-an' => 'After connecting, connection files and an',
                'button-will-be-available' => 'button will be available.',
                'if-your-key-has-a-different-name-use-that-public-key-and-add-its-matchin' => 'If your key has a different name, use that public key and add its matching private key\'s local location as an',
                'identityfile' => 'IdentityFile',
                'in-the-downloaded-connection-settings-your-private-key-stays-on-your-com' => 'in the downloaded connection settings. Your private key stays on your computer.',
                'if-vs-code-says-it-cannot-resolve-the-host-name-the-ssh-configuration-ha' => 'If VS Code says it cannot resolve the host name, the SSH configuration has not been installed or its Include line is missing.',
            ],
            'closing' => [
                'heading' => 'Close theme editing',
                'save-your-changes-first-closing-editing-disconnects-open-editors-but-kee' => 'Save changes first. Close browser editing and disable SSH separately before site data operations. Each control disconnects its own sessions without closing the other; saved files and public keys are kept.',
            ],
        ],
        'creation' => [
            'creation' => [
                'heading' => 'Create an environment',
                'add-a-separate-environment-for-value-it-will-run-on-the-same-worker-as-t' => 'Add a separate environment for :value. It will run on the same worker as the original environment.',
                'the-theme-is-copied-from-value-without-git-history-or-secrets-wordpress' => 'The theme is copied from :value, without Git history or secrets. WordPress content and uploads start fresh.',
                'custom-domains-need-their-dns-connection-set-up-separately' => 'Custom domains need their DNS connection set up separately.',
            ],
        ],
        'administrator' => [
            'account' => [
                'heading' => 'WordPress administrator account',
                'create-a-new-administrator-for' => 'Create a new administrator for',
                'they-will-have-full-control-of-this-wordpress-environment' => '. They will have full control of this WordPress environment.',
                'this-creates-a-new-account-only-in-the-selected-environment-existing-acc' => 'This creates a new account only in the selected environment. Existing accounts cannot be changed here. Share the password securely and ask the person to change it after signing in.',
                'use-at-least-12-characters-the-portal-does-not-save-this-password-or-ema' => 'Use at least 12 characters. Aeris does not save this password or email it to the user.',
            ],
        ],
        'overview' => [
            'environments' => [
                'heading' => 'Site environments',
                'manage-this-site-s-environments-actions-apply-only-to-the-environment-se' => 'Manage this site\'s environments. Actions apply only to the environment selected below.',
                'status-is-the-last-recorded-worker-status-all-environments-stay-on-the-s' => 'Status is the last recorded worker status. Environments can run on different workers assigned to the organization; each environment shows its own worker.',
            ],
            'hosting' => [
                'heading' => 'Hosting details',
                'worker-and-managed-routing-information-for-each-environment' => 'Worker and managed routing information for each environment.',
                'local-addresses' => 'Local addresses work only on the computer running the site; public routing is not configured for them.',
            ],
        ],
        'card' => [
            'change-address' => [
                'heading' => 'Change site address',
            ],
        ],
        'sync' => [
            'selection' => [
                'heading' => 'Selective environment sync',
                'copy-just-the-content-you-need-between-this-site-s-environments' => 'Copy just the content you need between this site\'s environments.',
            ],
            'database' => [
                'heading' => 'Choose database tables',
                'only-selected-tables-are-replaced-including-their-rows-related-tables-ma' => 'Only selected tables are replaced, including their rows. Related tables may need to be copied together. Database content can include users and administrator accounts.',
            ],
        ],
    ],
    'account' => [
        'security' => [
            'changing-your-password-does-not-sign-out' => 'Changing your password does not sign out other existing sessions.',
        ],
    ],
    'portal' => [
        'dashboard' => [
            'local-sites-are-separate-from-organization-owned' => 'Local sites are separate from organization-owned sites.',
            'an-overview-of-your-portal-and-local' => 'An overview of Aeris and local development.',
        ],
        'setup-introduction' => [
            'without-cloudflare-sites-use-worker-local-addresses' => 'Without Cloudflare, sites use worker-local addresses by default. You\'ll still need a connected worker to create sites.',
            'connect-a-worker-to-run-sites-then' => 'Connect a worker, pin a runtime for new environments, then choose whether to use Cloudflare for public addresses. The setup guide walks you through each step.',
        ],
        'setup' => [
            'a-worker-runs-your-sites-install-one' => 'A worker runs your sites. Install one on this machine or another host, then add its connection details to Aeris and pin a runtime release from the worker page before creating sites.',
            'for-organization-sites-assign-the-worker-to' => 'For organization sites, assign the worker to the organization too.',
            'cloudflare-is-optional-without-it-sites-use' => 'Cloudflare is optional. Without it, sites use a worker-local address by default; those addresses work in a browser on the worker host, not automatically on other devices.',
            'to-give-sites-public-addresses-connect-cloudflare' => 'To give sites public addresses, connect Cloudflare and enable automatic domains. Aeris can create site addresses and tunnels, and guide customers through connecting domains they own. Your workers need cloudflared installed.',
            'the-cloudflare-page-explains-how-to-find' => 'The Cloudflare page explains how to find your account and zone IDs, create a token, and prepare Cloudflare for SaaS if customers will use their own domains.',
        ],
        'site-list' => [
            'sites' => [
                'heading' => 'Development sites',
                'sites-use-a-registered-worker' => 'Sites use a registered worker.',
                'local-access-mode-must-remain-on-localhost' => 'Local access mode must remain on localhost.',
                'public-site-routing-must-be-configured-separately' => 'Public site routing must be configured separately.',
            ],
        ],
    ],
    'users' => [
        'access' => [
            'super-admins-manage-the-whole-portal-organization' => 'Super admins manage Aeris. Organization managers manage assigned organizations, including their sites and domains. View-only users can inspect organizations and users without making changes.',
        ],
        'form' => [
            'super-admins-manage-the-whole-portal-organization' => 'Super admins manage Aeris. Organization managers manage assigned organizations. View-only users cannot make changes.',
        ],
    ],
    'organizations' => [
        'creation' => [
            'start-with-a-name-you-can-add' => 'Start with a name. You can add people, sites and domains afterwards.',
        ],
        'detail' => [
            'leave-blank-for-unlimited-pending-and-verified' => 'Leave blank for unlimited. Pending and verified claims count; reducing this limit does not remove existing claims. This is not a site limit.',
            'leave-blank-for-unlimited-all-site-records' => 'Leave blank for unlimited. All site records, including unconfirmed reservations, count. Reducing the limit does not remove existing sites.',
            'assign-workers-available-for-this-organization-s' => 'Assign workers available for this organization\'s sites. Choose a worker when creating a site; all its environments stay on that worker.',
        ],
        'domains' => [
            'overview-connect' => 'Connect a domain you own to a site. You\'ll need access to the place where you manage your domain\'s DNS records.',
            'overview-verify' => 'First we\'ll check that you own the domain. Verification does not configure DNS routing, certificates, or hosting.',
            'choose-environment' => 'In the site environment’s Change site address section, select the verified domain and choose Set up domain. Add the records shown in the dialog and check DNS and certificate there. Once the checks pass, close the dialog and confirm the WordPress address change.',
            'dns-names' => 'Some DNS providers append the domain name automatically; avoid entering it twice.',
            'dns-routing' => 'Add the CNAME shown on the domain card. If your DNS is managed by Cloudflare, select DNS only unless Cloudflare-to-Cloudflare proxying has been configured. Root domains require CNAME flattening or an ALIAS record.',
            'dns-validation' => 'Check the domain and certificate and add any additional records Cloudflare requests. Wait for both to become active, then verify that the public address reaches your site. Cloudflare status alone does not verify public routing.',
            'wordpress-address' => 'Once the public address works, open the site to confirm a WordPress address change. Connecting DNS does not change the WordPress address.',
            'domain-removal' => 'To remove a domain in use, first switch its environment back to the default address and complete the change. Remove the unused domain here; its managed Cloudflare hostname and ingress are cleaned up automatically. DNS records at your provider remain unchanged. If cleanup cannot be confirmed, the domain stays reserved.',
            'for-example' => 'For example,',
            'www-example-com' => 'www.example.com',
            'enter-just-the-domain-name-without-https' => '. Enter just the domain name, without https:// or a path.',
            'unavailable' => 'Adding custom domains requires a connected Cloudflare account with Domains & Tunnels enabled.',
        ],
        'management' => [
            'create-organization-records-for-your-portal' => 'Create organization records in Aeris.',
        ],
        'creation-identifier' => [
            'a-unique-identifier-for-this-organization-use' => 'A unique identifier for this organization. Use lowercase letters and numbers, separated by hyphens.',
        ],
    ],
    'site-creation' => [
        'organization' => [
            'choose-your-first-environment-and-wordpress-administrator' => 'Choose your first environment and WordPress administrator. You can add the other environments later.',
            'provisioning' => 'Choose the first environment, its size and an assigned worker. The worker must have capacity for the selected size.',
            'these-details-are-for-signing-in-to' => 'These details are for signing in to WordPress, not Aeris.',
            'we-ll-set-up-a-site-address' => 'We\'ll set up a site address for you. You can connect a domain you own and change the address later.',
            'the-site-will-use-a-worker-local' => 'The site will use a worker-local address. Public domains require the connected Cloudflare Domains & Tunnels service.',
            'a-unique-name-used-for-the-site' => 'A unique name used for the site and theme. Use lowercase letters, numbers, hyphens or underscores.',
        ],
        'local' => [
            'creation' => [
                'heading' => 'Create a development site',
                'create-a-fresh-meros-theme-or-clone-a-trusted-existing-theme-existing-si' => 'Create a fresh Meros theme or clone a trusted existing theme. Existing site files and databases are never overwritten.',
                'public-credential-free-https-repositories-on-the-worker-s-allowed-hosts' => 'Public credential-free HTTPS repositories on the worker\'s allowed hosts only. The repository name becomes the theme slug and worker identifier, and must be unique. Only use trusted code; private repository authentication is not yet supported.',
                'used-for-the-theme-folder-and-worker-identifier-lowercase-letters-number' => 'Used for the theme folder and worker identifier. Lowercase letters, numbers, hyphens and underscores; must be unique.',
                'the-worker-selects-an-available-port-and-reports-it-back-to-the-portal' => 'The worker selects an available port and reports it to Aeris.',
                'at-least-12-characters-the-portal-does-not-save-this-password' => 'At least 12 characters. Aeris does not save this password.',
            ],
        ],
    ],
];
