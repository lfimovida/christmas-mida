# MIDA visual releases (DEV)

The visual release manager is opt-in per environment. Set `MIDA_VISUAL_ASSETS_ENABLED=true` **only in DEV** (the Coolify `app` service passes it to Laravel), then deploy the migration. Leave it false in production. Confirm that DEV and production use separate databases and storage volumes before enabling it; no release is copied between them.

CEO and SuperAdmin can manage releases. Give the 3D collaborator only the Spatie `manage mida visual assets` permission on their existing account, for example through an administrative Tinker session: `App\Models\User::findOrFail($id)->givePermissionTo('manage mida visual assets')`. This permission grants upload, preview, activation and rollback in the enabled environment, but does not grant MIDA chat, voice or business data access.

Open `/admin/mida-assets`. The first release needs both GLBs; later releases can upload one slot and explicitly reference another release for the unchanged slot. Each file is limited to 32 MiB and must be a self-contained glTF 2.0 GLB. The bust needs `idle` and `speaking` clips; the full model needs `stand` and `talk`. Both need a mouth morph compatible with the current renderer. Preview both variants before activation. Activating an older release is a rollback and creates a new audit event.

Until the first activation, MIDA uses the checked-in GLBs. If an active file is missing or its hash changes, the app logs the problem and returns to those checked-in models. GLB bytes live on the private storage volume, outside the image; back up that volume and the database together. Releases and activation events are retained; this feature does not delete files or publish to production.

Background, lighting, camera, PNG fallback/FAB, real conversation and voice preview remain outside this first version. Confirm the 3D collaborator's needs before adding those controls.
