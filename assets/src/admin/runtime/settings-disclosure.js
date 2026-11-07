export const openSettingsDisclosureFromHash = (
  documentRef = globalThis.document,
  locationRef = globalThis.location,
) => {
  const id = typeof locationRef?.hash === 'string' ? locationRef.hash.replace(/^#/, '') : '';
  if (id === '' || typeof documentRef?.getElementById !== 'function') return false;
  const target = documentRef.getElementById(id);
  if (!target || target.tagName !== 'DETAILS') return false;
  target.open = true;
  return true;
};

export const bindSettingsDisclosureLinks = (
  windowRef = globalThis.window,
  documentRef = globalThis.document,
) => {
  if (!windowRef || !documentRef?.querySelector?.('[data-ydwc-admin-page]')) return false;
  const open = () => openSettingsDisclosureFromHash(documentRef, windowRef.location);
  open();
  windowRef.addEventListener('hashchange', open);
  return true;
};
