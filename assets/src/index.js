export const pluginHandle = 'yandex-delivery-for-woocommerce';
export const POINT_PICKER_ENTRY_VERSION = 1;

let pointPickerModule;

export const loadPointPicker = (importer = () => import('./point-picker/index.js')) => {
  if (pointPickerModule) return pointPickerModule;

  const load = Promise.resolve()
    .then(() => importer())
    .then((module) => {
      if (!module || module.POINT_PICKER_API_VERSION !== 1
        || typeof module.createPointPicker !== 'function'
        || typeof module.createPickupPointRestSource !== 'function') {
        throw new Error('Unsupported point-picker API version.');
      }
      return module;
    });
  pointPickerModule = load;
  load.catch(() => {
    if (pointPickerModule === load) pointPickerModule = undefined;
  });

  return load;
};
