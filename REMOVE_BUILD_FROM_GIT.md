# Removing Build Folder from Git

If `public/build/` is already tracked in git, you need to remove it from tracking (but keep the files locally).

## Steps

1. **Remove from git tracking (keeps files locally):**
   ```bash
   git rm -r --cached public/build
   ```

2. **Commit the change:**
   ```bash
   git commit -m "Remove build folder from git tracking"
   git push origin main
   ```

3. **Verify it's ignored:**
   ```bash
   git status
   # Should not show public/build/ in untracked files
   ```

## Going Forward

- Build folder is now in `.gitignore`
- `deploy.sh` will build on the server automatically
- No need to commit build artifacts anymore


