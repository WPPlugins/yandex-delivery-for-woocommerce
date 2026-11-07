const TEXT_DOMAIN = 'yandex-delivery-for-woocommerce';

const runtime = () => globalThis.wp?.i18n;

export const __ = (text, domain = TEXT_DOMAIN) => runtime()?.__(text, domain) ?? text;

export const _x = (text, context, domain = TEXT_DOMAIN) => runtime()?._x(text, context, domain) ?? text;

export const _n = (single, plural, number, domain = TEXT_DOMAIN) => (
  runtime()?._n(single, plural, number, domain) ?? (number === 1 ? single : plural)
);

export const _nx = (single, plural, number, context, domain = TEXT_DOMAIN) => (
  runtime()?._nx(single, plural, number, context, domain) ?? (number === 1 ? single : plural)
);

export const sprintf = (format, ...values) => {
  const i18n = runtime();
  if (i18n?.sprintf) return i18n.sprintf(format, ...values);

  let cursor = 0;
  return format.replace(/%(?:(\d+)\$)?[sd]/g, (_match, position) => {
    const index = position ? Number(position) - 1 : cursor++;
    return String(values[index] ?? '');
  });
};

export { TEXT_DOMAIN };
