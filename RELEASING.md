# Releasing Brokerage OS updates

Client sites on 0.27.0 or later check `https://skelstem-updates.pages.dev/brokerage-os/feed.json`
about twice a day. They install an update only when it passes all three checks:

1. The feed is signed with the SKELSTEM release key (Ed25519). The public key is in
   `includes/licensing/class-updater.php`, and the private key stays on the release PC.
2. The downloaded ZIP's SHA-256 and size match the signed feed.
3. The site has an active licence, with the updates benefit when the licence lists benefits.
   An unlicensed site still sees the update, with a "renew your licence" note.

## One-time setup
1. On the release PC, open the Local site shell and run `php release-signing.php init`.
   Choose a passphrase. Back up `%USERPROFILE%\.skelstem\release-signing.json` offline.
2. Put the printed public key into `Updater::KEYS`, replacing `__SKELSTEM_RELEASE_PUBLIC_KEY__`.
   The build refuses to run while the placeholder is there.
3. Create a Cloudflare Pages project called `skelstem-updates` (Direct Upload).

## Every release
1. Bump the version in both places in `skelstem-brokerage-os.php`, then commit.
2. Run `bin/build-zip.sh`, which writes `dist/skelstem-brokerage-os-X.Y.Z.zip`.
3. Write 2–5 plain-language lines in `notes.txt`. Clients see them under "View details".
4. Run `php release-signing.php sign dist/skelstem-brokerage-os-X.Y.Z.zip --changelog=notes.txt`.
5. Upload the whole `update-feed` folder as a new deployment of `skelstem-updates`.
6. On the demo site, open Dashboard → Updates → Check again, and confirm the update installs.

Never reuse a version number. If a release is bad, ship a higher version with the fix.
WordPress 6.3+ rolls back automatically if an update fails while installing.
Keep the release key and passphrase apart: anyone who holds both can push code to every client site.
