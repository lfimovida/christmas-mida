# MIDA visual releases (DEV)

The visual release manager is opt-in per environment. Set `MIDA_VISUAL_ASSETS_ENABLED=true` **only in DEV** (the Coolify `app` service passes it to Laravel), then deploy the migration. Leave it false in production. Confirm that DEV and production use separate databases and storage volumes before enabling it; no release is copied between them.

CEO and SuperAdmin retain their existing access. Assign the collaborator the Spatie role `3D Designer`, created by the migration with only `manage mida visual assets`. The role sees MIDA and its 3D avatar by default, and its homepage offers only the `Assets visuais da MIDA` administrative shortcut to `/admin/mida-assets`. It grants upload, reuse, preview, activation and rollback, without CEO/SuperAdmin inheritance, general settings or unrelated administrative permissions. Voice defaults are unchanged.

## First DEV deployment

Set `MIDA_VISUAL_ASSETS_ENABLED=true`, deploy the code and the real existing assets `public/mida/avatar/mida.glb` and `public/mida/avatar/mida-full.glb`, then run in the DEV application directory:

```bash
php artisan config:clear
php artisan migrate --force
php artisan mida:bootstrap-visual-release
```

The bootstrap validates both GLBs and imports them into private versioned storage with generated paths, original names, MIME, size and SHA-256 metadata. When there are no releases, it creates an active release with note `Assets visuais atuais da MIDA`, no office GLB, the current scene defaults, revision 1 and a system activation event. The designer can immediately preview and reuse these assets. Repeated runs do not duplicate files/releases/events or change the active release/revision when a valid release exists. Missing or invalid source GLBs fail explicitly without partial records/imports; existing inconsistent releases require repair rather than automatic replacement.

Do not copy any local testing database, storage, notes, activation history or test GLBs (including `office-test.glb` and `mida-full-pink.glb`) to DEV. The command reads only the real shipped source GLBs, not local test releases. If `mida_visible_roles` was customized, include `3D Designer` in General Settings. If `MIDA_AVATAR_ROLES` is set explicitly, include `3D Designer` there too; defaults never override explicit environment settings. MIDA itself still requires its existing configuration/feature flag.

## Releases and 3D scene

Open `/admin/mida-assets`. Every release is an immutable composition of bust, full body, optional office GLB and scene config. A new release can explicitly reuse each element from any available prior release: for example #8 can use the bust from #4, full body from #6, office from #7 and another compatible scene config. No re-upload is needed. Activating an older release rolls back the entire composition and adds an audit event.

Avatar uploads are limited to 32 MiB each and office uploads to 64 MiB (room for embedded office geometry/textures while bounding storage and browser loading). All must be self-contained glTF 2.0 GLBs with valid binary headers/lengths and no URI resources. The bust needs `idle` and `speaking`; full body needs `stand` and `talk`; both need a supported mouth morph. The office needs usable scene/nodes/geometry, not avatar animation or morph targets. Configure PHP/web-server request limits to accommodate the intended uploads; the application reports rejected uploads and does not raise server limits itself.

Office and full-body models share one Canvas/Three.js scene, camera and lights. Scene config validates explicit bounded camera/light settings, avatar and environment positions, Y rotations and scales. Widget/Academia keep the bust without the office. Preview uses the selected release privately and does not activate it or expose chat/voice/data. Activation is global, transactional and revision-checked; MIDA refreshes the active composition when opened.

Until the first activation, MIDA uses the checked-in GLBs. If an active avatar file is missing or its hash changes, the app logs the problem and returns to those models. A missing/failed office leaves the avatar functional with the previous/default visual. GLB bytes live on the private storage volume, outside the image; back up that volume and the database together. Inactive releases can be hidden by soft deletion; the active release cannot be deleted, and files/history remain available for reused assets and audit.

## Limits and remaining validation

Validate the final composition with the real office GLB produced by the designer, including GPU/loading performance and physical placement. This is a DEV rollout, with no automatic promotion to production. A future promotion may copy only an approved active composition, not the full DEV history. Dynamic monitors, PDFs/documents, contextual UI and scene actions remain out of scope. Original PNG portrait/FAB fallbacks remain in use; the environment feature does not accept 2D background uploads.
