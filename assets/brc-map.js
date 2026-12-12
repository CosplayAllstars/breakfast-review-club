/*
 * Breakfast Review Club map.
 *
 * Manual confirmed pins only (the server decides; nothing is geocoded
 * or guessed here). Tiles come from the configured HTTPS tile URL with
 * visible attribution, loaded only for the view on screen: no bulk
 * download, no prefetching, no offline cache of our own, and the
 * browser's normal cache headers and referer are left alone, as the
 * OpenStreetMap tile policy asks. The venue list under the map is the
 * real content; if Leaflet or tiles fail, the list still works.
 */
(function () {
	'use strict';

	function textElement(tag, text) {
		var element = document.createElement(tag);
		element.textContent = text;
		return element;
	}

	function popup(marker) {
		// Built with textContent throughout: venue names are data, never
		// markup.
		var box = document.createElement('div');
		box.className = 'brc-map-popup';
		var heading = document.createElement('h4');
		var link = document.createElement('a');
		link.href = marker.url;
		link.textContent = marker.name;
		heading.appendChild(link);
		box.appendChild(heading);
		if (marker.town) {
			box.appendChild(textElement('p', marker.town));
		}
		if (marker.score) {
			var score = textElement('p', '');
			var strong = document.createElement('strong');
			strong.textContent = marker.score;
			score.appendChild(strong);
			box.appendChild(score);
		}
		box.appendChild(textElement('p', marker.evidence));
		box.appendChild(textElement('p', marker.access));
		return box;
	}

	function init(canvas) {
		var config;
		try {
			config = JSON.parse(canvas.getAttribute('data-brc-map'));
		} catch (error) {
			return;
		}
		if (!config || !config.markers || !config.markers.length) {
			return;
		}
		if (typeof window.L === 'undefined') {
			canvas.textContent = '';
			canvas.appendChild(textElement('p', 'The map library did not load. Every pinned venue is in the list below.'));
			return;
		}
		canvas.textContent = '';
		var map = window.L.map(canvas, {
			scrollWheelZoom: false,
			attributionControl: true
		});
		window.L.tileLayer(config.tileUrl, {
			maxZoom: 19,
			attribution: config.attribution
		}).addTo(map);

		var points = [];
		config.markers.forEach(function (marker) {
			var point = [marker.lat, marker.lng];
			points.push(point);
			window.L.marker(point, { title: marker.name, alt: marker.name })
				.addTo(map)
				.bindPopup(popup(marker));
		});

		if (config.centre && points.length > 1) {
			map.setView(config.centre, 12);
			map.fitBounds(window.L.latLngBounds(points.concat([config.centre])), { padding: [30, 30] });
		} else if (points.length === 1) {
			map.setView(points[0], 14);
		} else {
			map.fitBounds(window.L.latLngBounds(points), { padding: [30, 30] });
		}
		// A deliberate click or focus earns the scroll wheel; a page
		// scroll past the map should not be trapped by it.
		map.on('click focus', function () { map.scrollWheelZoom.enable(); });
		map.on('mouseout blur', function () { map.scrollWheelZoom.disable(); });
	}

	function ready() {
		var canvases = document.querySelectorAll('.brc-map-canvas[data-brc-map]');
		Array.prototype.forEach.call(canvases, init);
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', ready);
	} else {
		ready();
	}
})();
