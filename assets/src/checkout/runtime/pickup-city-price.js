// Woo owns the rate and currency formatting. Conceal the old amount while the address is being refreshed.
const cityInput = (doc, blocks) => {
  if (blocks) return doc.querySelector('#shipping-city');
  const prefix = doc.querySelector('#ship-to-different-address-checkbox')?.checked ? 'shipping' : 'billing';
  return doc.querySelector(`form.checkout [name="${prefix}_city"]`);
};

export const projectPickupPrices = (doc, blocks) => {
  const city = cityInput(doc, blocks)?.value.trim();
  if (!blocks) {
    for (const label of doc.querySelectorAll('[data-ydwc-pickup-city]')) {
      label.classList.toggle('ydwc-stale-price', city !== undefined && city !== label.dataset.ydwcPickupCity);
    }
    return;
  }
  const cart = globalThis.wp?.data?.select?.('wc/store/cart')?.getCartData?.();
  for (const pack of cart?.shippingRates || cart?.shipping_rates || []) {
    for (const rate of pack.shipping_rates || pack.shippingRates || []) {
      if (!/^yandex_delivery_pickup:\d+$/.test(rate.rate_id)) continue;
      const input = doc.querySelector(`input[value="${rate.rate_id}"]`);
      const label = input?.closest('label');
      const stale = city !== undefined && pack.destination?.city !== undefined && city !== pack.destination.city;
      label?.classList.toggle('ydwc-stale-price', stale || rate.price === '');
      if (stale && rate.selected) doc.documentElement.dataset.ydwcPendingShippingTotal = '1';
    }
  }
};

export const watchCheckoutCity = (doc, surface) => {
  // Mark Store API cart requests originating from Checkout Blocks. The standalone cart has its own rate cache.
  if (surface() === 'blocks') {
    globalThis.wp?.apiFetch?.use?.((options, next) => {
      if (!/^\/wc\/store\//.test(options.path || '')) return next(options);
      return next({ ...options, headers: { ...options.headers, 'X-YDWC-Checkout': '1' } });
    });
  }
  let timer;
  const changed = (event) => {
    const blocks = surface() === 'blocks';
    if (!surface() || (event.target !== cityInput(doc, blocks)
      && event.target.id !== 'ship-to-different-address-checkbox')) return;
    projectPickupPrices(doc, blocks);
    if (!blocks) {
      clearTimeout(timer);
      timer = setTimeout(() => globalThis.jQuery?.(doc.body).trigger('update_checkout'), 400);
    }
  };
  doc.addEventListener('input', changed);
  doc.addEventListener('change', changed);
};
