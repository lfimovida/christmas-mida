# Real Vida Seguros API Documentation

## Overview
This document lists all Real Vida Seguros APIs used in the application for policy simulation.

## Base URL
All APIs are hosted at: `https://sims.realvidaseguros.pt`

## Quick Reference Table

| API Endpoint | Method | Purpose | Status | Response to Frontend |
|--------------|--------|---------|--------|---------------------|
| `/authentication/authenticate` | POST | Get authentication token | ✅ Active | N/A (internal) |
| `/sims/fulllife/8/71` | POST | Vida Pleno (VP) simulation | ✅ Active | ❌ No (only success/error) |
| `/sims/health/aggregate/ext` | POST | Health (Saúde) simulation | ✅ Active | ✅ Yes (full response) |
| VH Simulation | - | Vida Habitação simulation | ❌ Not implemented | N/A |

---

## 1. Authentication API

### Endpoint
**POST** `/authentication/authenticate`

### Purpose
Obtains an authentication token required for all subsequent API calls.

### Request Parameters
| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `Username` | string | Yes | Real Vida Seguros username (from `RV_USERNAME` env variable) |
| `Password` | string | Yes | Real Vida Seguros password (from `RV_PASSWORD` env variable) |

### Request Format
- **Content-Type**: `application/x-www-form-urlencoded`
- **Method**: POST

### Response Format
**Success Response (200 OK):**
```json
{
  "token": "string"
}
```

**Error Response:**
- Returns error message in response body

### Implementation Location
- **File**: `app/Http/Controllers/SimulateController.php`
- **Method**: `getRVToken()`
- **Lines**: 15-36

---

## 2. Full Life (Vida Pleno - VP) Simulation API

### Endpoint
**POST** `/sims/fulllife/8/71`

### Purpose
Simulates a Full Life insurance policy (Vida Pleno - VP).

### Authentication
- **Type**: Bearer Token
- **Header**: `Authorization: Bearer {token}`
- Token obtained from Authentication API

### Request Parameters
The API accepts a JSON payload with the following structure. Note that certain fields are filtered out before sending:

**Fields Always Removed:**
- `name1`
- `name2`
- `policyHolderNIF`

**Conditionally Removed:**
- `risk18value` - Only removed if risk ID "18" is NOT in the `risks` array

**Expected Parameters** (based on form data):
| Parameter | Type | Description |
|-----------|------|-------------|
| `risks` | array | Array of risk IDs (e.g., ["18", ...]) |
| `risk18value` | number | Value for risk 18 (only sent if risk 18 is selected) |
| Other form fields | various | Additional policy configuration fields |

### Request Format
- **Content-Type**: `application/json`
- **Method**: POST
- **Body**: JSON object with filtered form data

### Response Format
**Success Response (200 OK):**
```json
{
  // Simulation results (exact structure depends on API)
  // Note: The actual response structure is not documented in the codebase
  // The response is logged but not returned to the frontend
}
```

**Error Response:**
- Returns error message in response body

### Implementation Location
- **File**: `app/Http/Controllers/SimulateController.php`
- **Method**: `getSimulationResultForVP()`
- **Lines**: 38-68
- **Route**: `POST /simulate/vida-pleno`
- **Controller Method**: `simulateVP()`
- **Frontend**: `resources/js/Components/Simulator/SimulatorVP.jsx`

### Notes
- ⚠️ **Important**: The API response is logged but NOT returned to the frontend
- The frontend only receives a success/error status: `{ success: true, message: "Form submitted successfully" }`
- All form data is logged before filtering
- The frontend component (`SimulatorVP.jsx`) doesn't use the API response data

---

## 3. Health (Saúde) Simulation API

### Endpoint
**POST** `/sims/health/aggregate/ext`

### Purpose
Simulates a Health insurance policy (Saúde) for household members.

### Authentication
- **Type**: Bearer Token
- **Header**: `Authorization: Bearer {token}`
- Token obtained from Authentication API

### Request Parameters

**Fields Removed:**
- `policyHolderNIF`

**Request Payload Structure:**
```json
{
  "agregados": [
    {
      "idade": number,
      "grauParentesco": number
    }
  ],
  "valorPretendido": number (optional)
}
```

**Parameter Details:**
| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `agregados` | array | Yes | Array of household members |
| `agregados[].idade` | number | Yes | Age of the household member |
| `agregados[].grauParentesco` | number | Yes | Relationship degree (1 = policy holder, other values from FamilyRelationship model) |
| `valorPretendido` | number | No | Desired coverage amount (optional) |

**Data Transformation:**
- Policy holder age (`policyHolderAge`) is added as first household member with `grauParentesco: 1`
- Additional household members from `houseHolders` array are added with their age and relationship
- Amount (`amount`) is converted to integer and sent as `valorPretendido` if provided

### Request Format
- **Content-Type**: `application/json`
- **Method**: POST
- **Body**: JSON object with transformed household data

### Response Format
**Success Response (200 OK):**
```json
{
  // Health insurance simulation results (exact structure depends on API)
  // Note: The actual response structure is not fully documented in the codebase
  // The response is returned directly to the frontend
}
```

**Error Response:**
- Returns error message in response body: `{ success: false, error: "error message" }`

### Implementation Location
- **File**: `app/Http/Controllers/SimulateController.php`
- **Method**: `getSimulationResultForHealth()`
- **Lines**: 70-126
- **Route**: `POST /simulate/saude`
- **Controller Method**: `simulateHealth()`
- **Frontend**: `resources/js/Components/Simulator/SimulatorHealth.jsx`

### Notes
- ✅ The full API response is returned directly to the frontend (unlike VP simulation)
- All form data and payload are logged
- The frontend receives the raw API response and logs it to console

---

## 4. Vida Habitação (VH) - Not Implemented

### Status
**NOT USING REAL VIDA SEGUROS API**

The VH (Vida Habitação) simulation exists in the frontend but does not call any Real Vida Seguros API. It currently shows mock/static results.

### Implementation Location
- **Frontend**: `resources/js/Components/Simulator/SimulatorVH.jsx`
- **Route**: `GET /simulate/vida-habitacao`
- **Controller Method**: `vh()` (only renders view, no API call)

---

## Environment Variables Required

The following environment variables must be set in `.env`:

```env
RV_USERNAME=your_username
RV_PASSWORD=your_password
```

---

## Summary

### APIs Currently in Use:
1. ✅ **Authentication API** - `/authentication/authenticate`
2. ✅ **Full Life (VP) Simulation API** - `/sims/fulllife/8/71`
3. ✅ **Health Simulation API** - `/sims/health/aggregate/ext`

### APIs NOT in Use:
- ❌ **Vida Habitação (VH)** - No API endpoint implemented

---

## Error Handling

All API calls use try-catch blocks and return appropriate error responses:
- Authentication failures return 500 with error message
- API call failures return 500 with error message
- All errors are logged using Laravel's Log facade

---

## Logging

All API interactions are logged:
- Form data before processing
- Filtered/transformed payloads
- API responses
- Errors

Logs can be found in Laravel's log files (typically `storage/logs/laravel.log`).

