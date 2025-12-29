# Running deploy.sh on Server

## Prerequisites

1. **SSH access** to your server (via cPanel Terminal or SSH client)
2. **Node.js installed** on the server (check with `node --version`)
3. **Git repository** already set up at `/public_html/app/`

## First Time Setup

### Step 1: Pull Latest Code (to get deploy.sh)
```bash
cd /public_html/app
git pull origin main
```

### Step 2: Make Script Executable
```bash
chmod +x deploy.sh
```

### Step 3: Verify Node.js is Available
```bash
node --version
npm --version
```
If not installed, you'll need to install Node.js on your server (contact your host or use Node Version Manager).

## Running the Deployment

### Option 1: Direct Execution (Recommended)
```bash
cd /public_html/app
./deploy.sh
```

### Option 2: Using Bash Explicitly
```bash
cd /public_html/app
bash deploy.sh
```

### Option 3: Using Full Path
```bash
bash /public_html/app/deploy.sh
```

## What the Script Does

1. ✅ Pulls latest code from git
2. ✅ Updates Composer dependencies
3. ✅ Updates npm dependencies
4. ✅ Builds frontend (`npm run build`)
5. ✅ Runs database migrations
6. ✅ Clears all Laravel caches
7. ✅ Syncs public folder to root
8. ✅ Recreates storage symlink

## Troubleshooting

### "Permission denied" error
```bash
chmod +x /public_html/app/deploy.sh
```

### "node: command not found"
- Node.js is not installed on the server
- Contact your hosting provider or install Node.js
- Some hosts require enabling Node.js in cPanel

### "rsync: command not found"
- rsync might not be available on your host
- Alternative: Use `cp -r` instead (modify script if needed)
- Or contact your host to enable rsync

### Script fails at npm install/build
- Check Node.js version matches your project (20.17.0)
- Check disk space: `df -h`
- Check npm permissions

### Check Script Logs
The script will show progress messages. If it fails, the error message will indicate where it stopped.

## Quick Commands

**Check if script exists:**
```bash
ls -la /public_html/app/deploy.sh
```

**Make executable (if needed):**
```bash
chmod +x /public_html/app/deploy.sh
```

**Run deployment:**
```bash
cd /public_html/app && ./deploy.sh
```


