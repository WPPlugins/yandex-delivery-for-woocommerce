/**
 * Produce map marker groups without copying or owning the point collection.
 * A point is intentionally returned by reference so every surface can use the
 * exact object supplied by the picker state.
 */
export function clusterMarkers(points, { distance = 48 } = {}) {
	const clusters = [];

	for (const point of points) {
		const position = markerPosition(point);
		let cluster = clusters.find((candidate) => (
			Math.abs(candidate.x - position.x) <= distance
			&& Math.abs(candidate.y - position.y) <= distance
		));

		if (!cluster) {
			cluster = { x: position.x, y: position.y, points: [] };
			clusters.push(cluster);
		}

		cluster.points.push(point);
	}

	return clusters;
}

function markerPosition(point) {
	const position = point.position || point.coordinates || point.location || point;

	return {
		x: Number(position.x ?? position.lng ?? position.longitude ?? 0),
		y: Number(position.y ?? position.lat ?? position.latitude ?? 0),
	};
}
