# CarrierWeb REST Proxy

Proxy REST multi-tenant stateless pour l'API CarrierWeb EAI. Convertit les requêtes REST/JSON en requêtes SOAP/XML vers CarrierWeb.

## Architecture

- **Stateless pass-through** : chaque requête est indépendante
- **Multi-tenant** : les credentials CarrierWeb sont transmis directement par le client
- **Pas de cache/DB** : proxy simple et transparent

## Endpoints

| Méthode | Path | Description |
|---|---|---|
| GET | `/api/health` | Healthcheck |
| GET | `/api/vehicles` | Véhicules (`cwReturnVehicles`) |
| GET | `/api/positions` | Positions (`cwReturnVehiclePositions`) |
| GET | `/api/drivers` | Conducteurs (`cwReturnDrivers`) |
| GET | `/api/trips` | Trajets (`cwReturnTrips`) |
| GET | `/api/jobs` | Missions (`cwReturnJobs`) |
| GET | `/api/alarms` | Alarmes (`cwReturnAlarms`) |
| GET | `/api/landmarks` | Points d'intérêt (`cwReturnLandmarks`) |
| GET | `/api/table/<TABLE>` | Table dynamique |

## Authentification

Header requis : `Authorization: Basic base64(username:password)`

Les credentials sont transmis tels quels à CarrierWeb sans validation locale.

## Query Parameters

- `limit` : nombre de résultats (1-10000, défaut 1000)

## Réponse format

```json
{
  "data": [...],
  "count": 123,
  "table": "cwReturnVehicles"
}
```

## Déploiement

Le projet est configuré pour Railway avec :

- Dockerfile PHP 8.2 CLI
- Configuration automatique via `railway.toml`
- Healthcheck `/api/health`

## Variables d'environnement

- `PORT` : port d'écoute (défaut 8080)
- `CARRIERWEB_EAI_BASE` : URL base CarrierWeb (défaut `https://eaiaws1.carrierweb.com/website/eai`)

## Tests

```bash
# Health
curl -i https://<URL>/api/health

# Sans auth
curl -i https://<URL>/api/vehicles

# Avec auth
curl -i -u "USERNAME:PASSWORD" "https://<URL>/api/vehicles?limit=10"

# Table dynamique
curl -i -u "USERNAME:PASSWORD" "https://<URL>/api/table/cwReturnDrivers?limit=5"

# CORS
curl -i -X OPTIONS -H "Origin: https://example.com" https://<URL>/api/vehicles
```
