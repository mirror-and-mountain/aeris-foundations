Aeris uses a GitHub App to start connector workflows and read their status. The App can reach private repositories wherever it is installed.

## Create the App

1. In GitHub, open **Settings → Developer settings → GitHub Apps → New GitHub App** for your account or organization.
2. Enter a name and homepage URL. Leave callback URLs empty and turn off **Webhook**.
3. Under **Repository permissions**, set **Actions** to *Read and write* and **Metadata** to *Read-only*. No other permissions are needed.
4. Create the App and note its **App ID**.
5. Choose **Generate a private key** and keep the downloaded `.pem` file.

## Install the App

1. Choose **Install App** and select only your connector repositories.
2. Note the installation ID: the number at the end of the installation's settings URL.

## Connect Aeris

1. Enter the App ID and installation ID.
2. Paste the whole `.pem` file into **Private key**. It is stored encrypted and never shown again.
3. Save, then choose **Check App**.
