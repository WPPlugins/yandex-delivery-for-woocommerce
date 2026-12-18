import { __ } from '../../i18n.js';

/** City candidates and point requests have independent generations; stale replies never restore a previous city. */
export const createDropoffCityControl = ({ findCities, initialCity = '', pickup = false }) => ({
  host, searchPoints, setSearchState, clearAddressSearch,
}) => {
  const doc = host.ownerDocument;
  const form = doc.createElement('form');
  form.className = 'ydwc-dropoff-city';
  const label = doc.createElement('label');
  label.textContent = pickup
    ? __('Recipient city', 'yandex-delivery-for-woocommerce')
    : __('Drop-off city', 'yandex-delivery-for-woocommerce');
  const prompt = pickup
    ? __('Choose a city to see pickup points.', 'yandex-delivery-for-woocommerce')
    : __('Enter and choose a city to load drop-off points.', 'yandex-delivery-for-woocommerce');
  const input = doc.createElement('input');
  input.type = 'search';
  input.value = initialCity;
  input.maxLength = 191;
  input.autocomplete = 'off';
  label.append(input);
  const find = doc.createElement('button');
  find.className = 'button button-secondary';
  find.type = 'submit';
  find.textContent = __('Find city', 'yandex-delivery-for-woocommerce');
  const status = doc.createElement('p');
  status.setAttribute('role', 'status');
  status.setAttribute('aria-live', 'polite');
  status.textContent = prompt;
  const variants = doc.createElement('div');
  variants.className = 'ydwc-dropoff-city__variants';
  form.append(label, find, status, variants);
  host.append(form);
  let geoId = null;
  let revision = 0;
  let destroyed = false;
  let busy = false;
  const current = (version) => !destroyed && version === revision;
  const clear = () => {
    revision += 1;
    geoId = null;
    variants.replaceChildren();
    clearAddressSearch();
    setSearchState({ status: 'idle', points: [], retry: null });
  };
  const load = async (cityId, version) => {
    if (!current(version) || geoId !== cityId) return;
    setSearchState({ status: 'loading', points: [], retry: null });
    try {
      const points = await searchPoints({ geo_id: cityId });
      if (current(version) && geoId === cityId) {
        setSearchState({ status: points.length ? 'ready' : 'empty', points, retry: null });
      }
    } catch (_) {
      if (current(version) && geoId === cityId) {
        setSearchState({ status: 'error', points: [], retry: () => load(cityId, version) });
      }
    }
  };
  input.addEventListener('input', () => {
    clear();
    status.textContent = prompt;
  });
  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (busy) return;
    clear();
    const location = input.value.trim();
    if (!location) {
      status.textContent = __('Enter a city name.', 'yandex-delivery-for-woocommerce');
      return;
    }
    const version = revision;
    status.textContent = __('Searching for cities…', 'yandex-delivery-for-woocommerce');
    try {
      const cities = await findCities(location);
      if (!current(version)) return;
      if (!Array.isArray(cities) || cities.some((city) => !Number.isSafeInteger(city?.geo_id)
        || city.geo_id <= 0 || typeof city.address !== 'string' || !city.address.trim())) {
        throw new TypeError('Invalid city variants.');
      }
      status.textContent = cities.length
        ? __('Choose a city from the results.', 'yandex-delivery-for-woocommerce')
        : __('No cities found. Try a more specific name.', 'yandex-delivery-for-woocommerce');
      cities.forEach((city) => {
        const choose = doc.createElement('button');
        choose.className = 'button button-secondary';
        choose.type = 'button';
        choose.textContent = city.address;
        choose.disabled = busy;
        choose.addEventListener('click', () => {
          if (busy) return;
          revision += 1;
          geoId = city.geo_id;
          input.value = city.address;
          variants.replaceChildren();
          status.textContent = city.address;
          clearAddressSearch();
          void load(city.geo_id, revision);
        });
        variants.append(choose);
      });
    } catch (_) {
      if (current(version)) {
        status.textContent = __('Cities could not be loaded. Try again.', 'yandex-delivery-for-woocommerce');
      }
    }
  });
  return {
    hasSelection: () => geoId !== null,
    focus: () => input.focus(),
    setBusy(value) {
      busy = value;
      form.querySelectorAll('input, button').forEach((node) => { node.disabled = value; });
    },
    destroy() {
      destroyed = true;
      revision += 1;
      form.remove();
    },
  };
};
