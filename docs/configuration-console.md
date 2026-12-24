# Configuration console

Open `https://localhost:443/console` through the installation's HTTPS proxy. Forward `/console`, its three assets under `/console/`, `/api/v1/`, and the enabled health and monitoring routes to `/app/public/index.php` with the FastCGI settings in the [operations guide](operations.md). The loopback PHP-FPM port speaks FastCGI. A browser needs the HTTPS listener. To work with another installation, enter its trusted HTTPS origin, select **Connect**, check the hostname, and sign in there. The console keeps bearer tokens in page memory. Sign out or close the tab when finished.

## Applications and environments

1. Expand **Register an application**, enter a master JSON object, and select **Save master configuration**. Save the returned application ID, owner ID and owner credential in your credential store. The master write completes asynchronously.
2. Sign in as the application owner. Choose **dev**, **qa** or **prod**, enter its overlay JSON (use `{}` to inherit the master), and select **Create Environment**. Each creation adds one independently authenticated client. Save its issued credential.
3. Select **Client** to create a child. Enter its ID and select an existing client under **Inherit from**. Blank, null and empty child overlays inherit the parent's resolved configuration. The application owner controls client creation, parent relationships, subscriptions and exclusions.
4. Use **Search saved configurations** to find versions by application ID, version or UTC date. Open a result to inspect its template. **Restore selected version** creates a new version with the historical template and inheritance graph. Each owner credential belongs to one application. Sign in with the corresponding credential to work on another.
5. **Revoke configuration** suspends client access. **Reinstate configuration** restores access for otherwise active clients. Owners can enroll and replace offline recovery codes in **Application access**. [Recovery procedure](operations.md#recover-an-established-owner-account)

## Client edits

For `master → dev → alice`, Alice signs in with the application ID, client ID and her own secret. Her editor shows one document. It includes the master values, the dev overrides and then her local overrides. Each parent's exclusions take effect before the next child inherits. Alice cannot fetch the template, the graph, siblings or historical versions. Changes to Alice propagate to her descendants, if the owner has assigned any.

Edit the resolved document and select **Save changes**. CCS compares it with the authorized version and writes changes only to Alice's overlay. Unchanged values continue to inherit. Removing a member drops its local override so the inherited value can reappear. A member explicitly set to JSON null remains null. Arrays replace as whole values and retain their order. **Clear my overrides** removes all local values and preserves owner-managed exclusions and callback settings. Reload and reapply an edit if the version changes before commit.

The console formats JSON with two-space indentation and orders object keys recursively, including objects in arrays. Numeric-looking keys sort as strings. Large JSON number literals retain their precision. Formatting affects presentation only.

## Health

Refresh **Health** to check API liveness and database/runtime readiness. Supply the installation's separate monitoring token to read worker heartbeat times and backup and verification outcomes. Missing measurements are reported as unavailable. Use the broker's operational checks for direct RabbitMQ health. The console shows the latest worker observations available through CCS.
