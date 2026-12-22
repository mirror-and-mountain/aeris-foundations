A connector is the GitHub Actions workflow that creates worker servers with a provider in one location. To run servers in several locations, add a connector for each, usually the same repository with a different GitHub environment holding that location's data centre and network settings. Start from a public template such as [mirror-and-mountain/aeris-katapult-connector](https://github.com/mirror-and-mountain/aeris-katapult-connector), or use your own customised copy.

## Add a connector

1. **Create the repository.** Use the template (or fork it) and customise it if needed. It can be private.
2. **Install the App.** Add the repository to the GitHub App installation.
3. **Create the environment.** In the repository, open **Settings → Environments → New environment** (for example `aeris-provisioning`). Environments are not copied from templates.
   - Limit deployment branches and tags to the version you will use, for example `1.x`.
   - Leave **Required reviewers** off, or every run waits for approval.
4. **Add Variables and Secrets** to that environment:
   - `AERIS_HELPER_REPOSITORY` and `AERIS_HELPER_REF`. Use the helper version matching the connector, for example `1.x`.
   - The provider Variables and Secrets listed in the connector's README, such as `KATAPULT_API_TOKEN`.
   - `AERIS_HELPER_TOKEN`, a read-only token, only if the helper repository is private.
5. **Add it in Aeris.** Choose its location, then enter the repository (`owner/name`), workflow file, version and environment name. For the version, use a version branch such as `1.x` to receive compatible fixes, or a release tag such as `v1.0.0` to pin an exact release. Only enter an installation ID if the repository belongs to a different account from the default installation.
6. **Check access.** Save and choose **Check access**. The status should read **Access confirmed**.
7. **Use it.** Choose it on a provisioning profile.

Aeris only stores the repository, workflow, ref and environment. Keep provider credentials in the GitHub environment.
