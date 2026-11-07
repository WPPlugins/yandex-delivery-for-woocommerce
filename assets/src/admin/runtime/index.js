import '../admin.css';
import { bindSettingsDisclosureLinks } from './settings-disclosure.js';

export * from '../../../../src/Infrastructure/WordPress/Composition/Admin/warehouse-setup-adapter.js';
export * from './settings-disclosure.js';

if (typeof globalThis.document !== 'undefined') {
  if (globalThis.document.readyState === 'loading') {
    globalThis.document.addEventListener('DOMContentLoaded', () => bindSettingsDisclosureLinks(), { once: true });
  } else bindSettingsDisclosureLinks();
}
