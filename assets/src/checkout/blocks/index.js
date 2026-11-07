/** Native Store API selection transport; server snapshots are the only UI state. */
export function createBlocksCheckoutAdapter({
  selectionEndpoint,
  renderSelection,
  renderGroup = () => {},
  onError = () => {},
}) {
  if (!selectionEndpoint || typeof selectionEndpoint.select !== 'function'
    || typeof selectionEndpoint.read !== 'function' || typeof selectionEndpoint.reset !== 'function'
    || typeof renderSelection !== 'function' || typeof renderGroup !== 'function') {
    throw new TypeError('A native Store selection endpoint and renderer are required.');
  }

  let selection = null;
  const apply = (response) => {
    const next = response && response.selection;
    if (next !== null && next !== undefined
      && (typeof next !== 'object' || typeof next.pickup_point_id !== 'string' || next.pickup_point_id.trim() === '')) {
      throw new Error('Store selection endpoint returned an invalid snapshot.');
    }
    selection = next || null;
    if (Object.prototype.hasOwnProperty.call(response, 'group')) renderGroup(response.group);
    renderSelection(selection);
    return selection;
  };

  return Object.freeze({
    async select(request) {
      return apply(await selectionEndpoint.select(request));
    },
    async read(request) {
      try {
        return apply(await selectionEndpoint.read(request));
      } catch (error) {
        onError(error);
        throw error;
      }
    },
    async reset(request) {
      return apply(await selectionEndpoint.reset(request));
    },
    getSelection: () => selection,
  });
}
