// LF-1843 — OpenClaw plugin: every inbound message goes to Mida; no model ever runs here.
import { ask, BUSY } from './doorway.js';

export default {
  id: 'lf-openclaw-doorway',
  name: 'LF Mida doorway',
  description: 'Claims every inbound message and answers it with Mida (signed POST to the platform).',
  register(api) {
    api.on('before_dispatch', async (event, ctx) => {
      // A group/server channel is never answered with a person's Mida data: stay silent.
      if (event.isGroup === true) return { handled: true };
      const account = ctx?.senderId ?? event.senderId;
      const channel = event.channel ?? ctx?.channelId;
      if (!account || !channel) return { handled: true, text: BUSY };
      const text = await ask({
        url: process.env.MIDA_DOORWAY_URL,
        key: process.env.MIDA_DOORWAY_KEY,
        channel,
        account,
        messageId: event.messageId ?? ctx?.messageId,
        text: event.content,
      });
      return { handled: true, text };
    });
  },
};
