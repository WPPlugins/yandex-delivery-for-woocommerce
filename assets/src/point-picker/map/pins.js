export const pinKind = ({ type, operator_id: operator }) => {
	if (operator === '5post') return type === 'terminal' ? '5post-locker' : '5post';
	if (type === 'terminal') return 'locker';
	if (type !== 'pickup_point') return 'other';
	return operator === 'market_l4g' ? 'market' : 'pickup';
};

export const pinOptions = (baseUrl, kind, selected, hasPrice, priceLayout) => {
	if (!baseUrl) {
		const color = selected ? 'red' : 'blue';
		return { preset: `islands#${color}${hasPrice ? 'StretchyIcon' : 'DotIcon'}` };
	}
	return {
		iconLayout: hasPrice ? 'default#imageWithContent' : 'default#image',
		...(hasPrice ? { iconContentLayout: priceLayout, iconContentOffset: [37, 5] } : {}),
		iconImageHref: `${baseUrl}/${kind}${selected ? '-selected' : ''}.svg`,
		iconImageSize: [40, 44],
		iconImageOffset: [-20, -42],
	};
};
