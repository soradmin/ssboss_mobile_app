Deep links for SSBOSS mobile app
================================

The site document root is the folder with index.php and index.html (not public/).
Upload this .well-known folder there so the files are reachable at:

  https://ssboss.shop/.well-known/assetlinks.json
  https://ssboss.shop/.well-known/apple-app-site-association

Rules:
- apple-app-site-association MUST have NO .json extension
- Serve it as application/json (not text/html), HTTPS, no redirect
- Team ID is already set: ST8GGYYN2F (Apple Development: Shukrona Saifuddinova)
- App ID com.ssboss.ssbossmp must have the Associated Domains capability, then ship a new iOS build
- For Android: if Play App Signing is ON, also add the "App signing key certificate"
  SHA-256 from Play Console → App integrity into assetlinks.json
  (upload key fingerprint is already included)

After upload, verify:
  https://ssboss.shop/.well-known/assetlinks.json
  https://ssboss.shop/.well-known/apple-app-site-association
