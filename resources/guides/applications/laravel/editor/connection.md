Use any ordinary SSH client. Cloudflare integration and an operator-configured reachable SSH address are required; no Cloudflare client or login is needed.

1. Paste public keys or upload .pub files and enable SSH access. Keep private keys on your own computer.
2. Use the displayed SSH hostname, port and username. Add -i with your private key path if it is not a default SSH identity. The workspace contains only this environment’s Laravel project root, where you can run `php artisan`, `composer`, `npm` and `git`.
3. You can download connection settings and the trusted server key into ~/.ssh, then add Include \<downloaded-name\>.conf to ~/.ssh/config. Keep strict host-key verification enabled. VS Code Remote - SSH can also use these ordinary SSH settings.

If your key has a different name, use that public key and add its matching private key's local location as an `IdentityFile` in the downloaded connection settings. Your private key stays on your computer.

The environment's `APP_ENV`, `APP_URL` and database settings come from the platform, so edit `.env` only for your own application settings. SSH closes after 30 idle minutes, independently of browser editing. Terminal and VS Code activity extend access; network keepalives and SFTP traffic alone do not. Disable SSH before backups or other data operations.
