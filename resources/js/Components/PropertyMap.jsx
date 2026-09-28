import { useEffect, useState } from 'react';
import { MapContainer, TileLayer, Marker, Popup, useMap } from 'react-leaflet';
import L from 'leaflet';
import 'leaflet/dist/leaflet.css';

// Fix for default marker icons in React-Leaflet
delete L.Icon.Default.prototype._getIconUrl;
L.Icon.Default.mergeOptions({
    iconRetinaUrl: 'https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.7.1/images/marker-icon-2x.png',
    iconUrl: 'https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.7.1/images/marker-icon.png',
    shadowUrl: 'https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.7.1/images/marker-shadow.png',
});

// Component to handle map view updates
function MapViewUpdater({ center, zoom }) {
    const map = useMap();

    useEffect(() => {
        if (center) {
            map.setView(center, zoom || 15);
        }
    }, [center, zoom, map]);

    return null;
}

export default function PropertyMap({
    location,
    coordinates = null,
    className = ""
}) {
    const [position, setPosition] = useState(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState(null);

    useEffect(() => {
        const geocodeLocation = async () => {
            setLoading(true);
            setError(null);

            // If coordinates are provided, use them directly
            if (coordinates && coordinates.lat && coordinates.lng) {
                setPosition([coordinates.lat, coordinates.lng]);
                setLoading(false);
                return;
            }

            // Otherwise, geocode the location name
            if (location) {
                try {
                    // Use Nominatim (OpenStreetMap) for geocoding - free and no API key needed
                    const response = await fetch(
                        `https://nominatim.openstreetmap.org/search?format=json&q=${encodeURIComponent(location)}&limit=1`,
                        {
                            headers: {
                                'User-Agent': 'LF-Seguros-Web-App' // Required by Nominatim
                            }
                        }
                    );

                    const data = await response.json();

                    if (data && data.length > 0) {
                        const { lat, lon } = data[0];
                        setPosition([parseFloat(lat), parseFloat(lon)]);
                    } else {
                        setError('Localização não encontrada');
                        // Default to Vila Real, Portugal if geocoding fails
                        setPosition([41.2953, -7.7453]);
                    }
                } catch (err) {
                    console.error('Erro ao geocodificar localização:', err?.message);
                    setError('Erro ao carregar mapa');
                    // Default to Vila Real, Portugal if geocoding fails
                    setPosition([41.2953, -7.7453]);
                } finally {
                    setLoading(false);
                }
            } else {
                // Default to Vila Real, Portugal if no location provided
                setPosition([41.2953, -7.7453]);
                setLoading(false);
            }
        };

        geocodeLocation();
    }, [location, coordinates]);

    if (loading) {
        return (
            <div className={`w-full h-full flex items-center justify-center bg-primary-light ${className}`}>
                <div className="text-center">
                    <div className="w-16 h-16 mx-auto mb-4 bg-neutral-200 rounded-full flex items-center justify-center animate-pulse">
                        <div className="w-4 h-4 bg-neutral-400 rounded-full"></div>
                    </div>
                    <p className="text-neutral-600 text-sm">A carregar mapa...</p>
                </div>
            </div>
        );
    }

    if (!position) {
        return (
            <div className={`w-full h-full flex items-center justify-center bg-primary-light ${className}`}>
                <div className="text-center p-8">
                    <div className="w-16 h-16 mx-auto mb-4 bg-neutral-200 rounded-full flex items-center justify-center">
                        <div className="w-4 h-4 bg-neutral-400 rounded-full"></div>
                    </div>
                    <p className="text-neutral-600 text-sm">Mapa não disponível</p>
                    {error && <p className="text-primary-light0 text-xs mt-2">{error}</p>}
                </div>
            </div>
        );
    }

    return (
        <div className={`w-full h-full ${className}`}>
            <MapContainer
                center={position}
                zoom={15}
                scrollWheelZoom={true}
                className="w-full h-full rounded-2xl"
                style={{ zIndex: 0 }}
            >
                <TileLayer
                    attribution='&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
                    url="https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png"
                />
                <Marker position={position}>
                    <Popup>
                        <div className="text-sm font-medium">
                            {location || 'Localização'}
                        </div>
                    </Popup>
                </Marker>
                <MapViewUpdater center={position} zoom={15} />
            </MapContainer>
        </div>
    );
}

