# Maintenance Mode Setup

This setup allows you to easily enable/disable maintenance mode for your website.

## Files

- `public/maintenance.html` - The maintenance page shown to visitors
- `public/.htaccess` - Normal operation (current active config)
- `public/.htaccess.maintenance` - Maintenance mode config

## How to Activate Maintenance Mode

### Option 1: Using File Manager (cPanel)

1. Go to `/public_html/` (or your public root directory)
2. Rename `.htaccess` to `.htaccess.normal`
3. Rename `.htaccess.maintenance` to `.htaccess`
4. Done! Your site is now in maintenance mode

### Option 2: Using SSH/Terminal

```bash
cd /public_html
mv .htaccess .htaccess.normal
mv .htaccess.maintenance .htaccess
```

### Option 3: Using a Simple Script

Create a file `toggle-maintenance.sh` in your project root:

```bash
#!/bin/bash
cd public
if [ -f .htaccess.maintenance ]; then
    # Activate maintenance
    mv .htaccess .htaccess.normal
    mv .htaccess.maintenance .htaccess
    echo "✅ Maintenance mode ACTIVATED"
else
    # Deactivate maintenance
    mv .htaccess .htaccess.maintenance
    mv .htaccess.normal .htaccess
    echo "✅ Maintenance mode DEACTIVATED"
fi
```

Make it executable:
```bash
chmod +x toggle-maintenance.sh
```

Then run:
```bash
./toggle-maintenance.sh
```

## How to Deactivate Maintenance Mode

### Option 1: Using File Manager (cPanel)

1. Go to `/public_html/`
2. Rename `.htaccess` to `.htaccess.maintenance`
3. Rename `.htaccess.normal` to `.htaccess`
4. Done! Your site is back online

### Option 2: Using SSH/Terminal

```bash
cd /public_html
mv .htaccess .htaccess.maintenance
mv .htaccess.normal .htaccess
```

## What Happens in Maintenance Mode

- All visitors (except those accessing specific files) are redirected to `maintenance.html`
- The HTTP status code is 503 (Service Unavailable)
- The following are still accessible:
  - `/maintenance.html` (the maintenance page itself)
  - `/favicon.ico` and `/logo.ico`
  - `/robots.txt`
  - `/img/` directory (images)
  - `/fonts/` directory (fonts)
  - `/build/` directory (build assets, in case you need to update the maintenance page)

## Customizing the Maintenance Page

Edit `public/maintenance.html` to:
- Change the message
- Update contact information (WhatsApp link)
- Modify colors/styling to match your brand
- Add estimated downtime
- Add social media links

## Important Notes

1. **Always test locally first** - Make sure maintenance mode works before deploying
2. **Keep both .htaccess files** - Don't delete `.htaccess.normal` or `.htaccess.maintenance`
3. **Backup before changes** - Always backup your `.htaccess` before making changes
4. **Check file permissions** - Ensure `.htaccess` files are readable by the web server

## Quick Reference

| Action | Command |
|--------|---------|
| **Activate** | `cd public && mv .htaccess .htaccess.normal && mv .htaccess.maintenance .htaccess` |
| **Deactivate** | `cd public && mv .htaccess .htaccess.maintenance && mv .htaccess.normal .htaccess` |
| **Check status** | `ls -la public/.htaccess*` |

## Troubleshooting

### Maintenance page not showing?

1. Check that `.htaccess` is the maintenance version:
   ```bash
   head -5 public/.htaccess
   ```
   Should show "MAINTENANCE MODE" comment

2. Check file permissions:
   ```bash
   chmod 644 public/.htaccess
   ```

3. Clear browser cache or test in incognito mode

4. Check server error logs for Apache/mod_rewrite issues

### Can't access admin panel?

The maintenance mode blocks ALL traffic. If you need to access the admin panel during maintenance, you'll need to:
- Temporarily disable maintenance mode
- Or modify `.htaccess.maintenance` to allow your IP address (advanced)

### Want to allow specific IPs during maintenance?

Add this to `.htaccess.maintenance` before the maintenance redirect rules:

```apache
# Allow specific IP addresses (replace with your IP)
RewriteCond %{REMOTE_ADDR} !^123\.456\.789\.0$ [NC]
RewriteCond %{REMOTE_ADDR} !^::1$ [NC]  # Allow localhost IPv6
```

