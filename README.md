# WebPix Optimizer for OpenCart 4.x

WebPix Optimizer connects your OpenCart storefront to WebPix CDN and automatically rewrites public frontend asset URLs.

## Installation (OpenCart 4.1)

1. Upload `webpix_optimizer.ocmod.zip` via **Extensions > Installer**
2. Click the green **Install** button in the Installer list
3. Go to **Extensions > Extensions > Modules**
4. Find **WebPix Optimizer** and click **Install** (green +)
5. Click **Edit**, fill credentials, set **Status = Enabled**, click **Save**
6. Clear cache: **Dashboard > Developer Settings > Theme Refresh**

## Notes

- Requires OpenCart 4.x (tested path for 4.1.0.3)
- Events are re-registered on every Save and on opening module settings
- Store assets must be publicly reachable by URL
