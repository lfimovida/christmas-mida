# Real Vida Seguros API Documentation

## Overview
This document lists all Real Vida Seguros APIs used in the application for policy simulation.

## Base URLs
- **REST APIs**: `https://sims.realvidaseguros.pt`
- **VH WebService**: `https://online.realvidaseguros.pt/apiSimuladorRH/WsSimuladorRH.asmx`

## Quick Reference Table

| API Endpoint | Method | Purpose | Status | Response to Frontend |
|--------------|--------|---------|--------|---------------------|
| `/authentication/authenticate` | POST | Get authentication token | ✅ Active | N/A (internal) |
| `/sims/fulllife/8/71` | POST | Vida Pleno (VP) simulation | ✅ Active | ✅ Yes (full response) |
| `/sims/health/aggregate/ext` | POST | Health (Saúde) simulation | ✅ Active | ✅ Yes (full response) |
| `/sims/apg/quote` | POST | Acidentes Pessoais simulation (APG) | ✅ Active | ✅ Yes (full response) |
| VH WebService | SOAP | Vida Habitação simulation | ✅ Active | ✅ Yes (full response) |

---

## Environment Variables

The following environment variables must be set in `.env`:

### For VP, Saúde, and Acidentes Pessoais APIs:
```env
RV_USERNAME_VP=MRVH282691@REALVIDASEGUROS.PT
RV_PASSWORD_VP=tAKc%KX*ndAw&r5A
```

### For VH (Vida Habitação) API:
```env
RV_USERNAME_VH=MRVH282691
RV_PASSWORD_VH=r4HZa2j5TKi7m3
```

### Backward Compatibility:
If the specific variables are not set, the system will fall back to:
```env
RV_USERNAME=your_username
RV_PASSWORD=your_password
```

---

## 1. Authentication API

### Endpoint
**POST** `https://sims.realvidaseguros.pt/authentication/authenticate`

### Purpose
Obtains an authentication token required for all subsequent REST API calls (VP, Saúde, Acidentes Pessoais).

### Request Parameters
| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `Username` | string | Yes | Real Vida Seguros username |
| `Password` | string | Yes | Real Vida Seguros password |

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

---

## 2. Full Life (Vida Pleno - VP) Simulation API

### Endpoint
**POST** `https://sims.realvidaseguros.pt/sims/fulllife/8/71`

### Purpose
Simulates a Full Life insurance policy (Vida Pleno - VP).

### Authentication
- **Type**: Bearer Token
- **Header**: `Authorization: Bearer {token}`
- Token obtained from Authentication API

### Request Parameters
The API accepts a JSON payload. Certain fields are filtered out before sending:

**Fields Always Removed:**
- `name1`
- `name2`
- `policyHolderNIF`

**Conditionally Removed:**
- `risk18value` - Only removed if risk ID "18" is NOT in the `risks` array

**Expected Parameters:**
| Parameter | Type | Description |
|-----------|------|-------------|
| `numberOfInsurances` | integer | Number of insured people |
| `birthDay1Insurance` | string | Birth date of first insured (ISO 8601 format) |
| `birthDay2Insurance` | string | Birth date of second insured (ISO 8601 format, optional) |
| `capital` | string | Insured capital amount |
| `deadLine` | string | Policy term in years |
| `parcel` | string | Payment splitting option |
| `date` | string | Contract start date (ISO 8601 format) |
| `paymentType` | string | Payment type code |
| `risks` | array | Array of risk/coverage IDs |
| `risk18value` | number | Value for risk 18 (only if risk 18 is selected) |

### Request Format
- **Content-Type**: `application/json`
- **Method**: POST
- **Body**: JSON object with filtered form data

### Response Format
**Success Response (200 OK):**
```json
{
  // Simulation results (structure depends on API)
}
```

**Error Response:**
- Returns error message with error codes (900-915)

### Error Codes
See section on Error Handling below.

### Implementation Location
- **File**: `app/Http/Controllers/SimulateController.php`
- **Method**: `getSimulationResultForVP()`
- **Route**: `POST /simulate/vida-pleno`
- **Frontend**: `resources/js/Components/Simulator/SimulatorVP.jsx`

---

## 3. Health (Saúde) Simulation API

### Endpoint
**POST** `https://sims.realvidaseguros.pt/sims/health/aggregate/ext`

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
| `agregados[].grauParentesco` | number | Yes | Relationship degree (1 = policy holder) |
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
  // Health insurance simulation results
}
```

**Error Response:**
- Returns error message with error codes (900-915)

### Implementation Location
- **File**: `app/Http/Controllers/SimulateController.php`
- **Method**: `getSimulationResultForHealth()`
- **Route**: `POST /simulate/saude`
- **Frontend**: `resources/js/Components/Simulator/SimulatorHealth.jsx`

---

## 4. Personal Accidents (Acidentes Pessoais) Simulation API - APG

### Endpoint
**POST** `https://sims.realvidaseguros.pt/sims/apg/quote`

### Purpose
Simulates a Personal Accidents insurance policy (Acidentes Pessoais) using the APG (Real Vida Seguros Gateway Sims) API.

### Authentication
- **Type**: Bearer Token
- **Header**: `Authorization: Bearer {token}`
- Token obtained from Authentication API

### Request Parameters

**Request Payload Structure (QuoteRequestV2Dto):**
```json
{
  "birthday": "string (date-time)",
  "payment": "integer (enum)",
  "version": "integer (enum)",
  "professionCode": "integer (optional, nullable, 1-999)",
  "professionRisk": "integer (optional)",
  "quoteQuestions": "array (optional, nullable)"
}
```

**Parameter Details:**
| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `birthday` | string (date-time) | Yes | Policy holder's birth date in ISO 8601 format |
| `payment` | integer (enum) | Yes | Payment frequency: 65=Yearly, 77=Monthly, 83=Semester, 84=Quarterly |
| `version` | integer (enum) | Yes | Version type: 29=Extra Profissional, 30=Profissional e Extra Profissional |
| `professionCode` | integer | No | Code of the profession (1-999) |
| `professionRisk` | integer | No | Risk level of the profession |
| `quoteQuestions` | array | No | Array of `{questionNumber: string, answer: boolean}` objects |

**QuoteQuestionDto Structure:**
```json
{
  "questionNumber": "string",
  "answer": "boolean"
}
```

### Supporting Endpoints

#### Get Professions
- **Endpoint**: `GET https://sims.realvidaseguros.pt/sims/apg/profession`
- **Method**: GET
- **Response**: Array of `ProfessionDto` objects with `code`, `name`, and `risk` properties

#### Get Questions by Profession
- **Endpoint**: `GET https://sims.realvidaseguros.pt/sims/apg/question/{id}`
- **Method**: GET
- **Path Parameter**: `id` (integer) - Profession code
- **Response**: Boolean (indicating if questions exist) or array of questions

### Request Format
- **Content-Type**: `application/json`
- **Method**: POST
- **Body**: JSON object matching `QuoteRequestV2Dto` schema

### Response Format
**Success Response (200 OK) - QuoteDto:**
```json
{
  "results": [
    {
      "name": "string",
      "value": "number (double)",
      "options": ["QuoteResultDto array (optional)"]
    }
  ],
  "message": "string (optional)"
}
```

**Error Response:**
- 400: Bad request (validation errors)
- 401: Unauthorized
- 500: Server error (ErrorDto structure)

### Implementation Location
- **File**: `app/Http/Controllers/SimulateController.php`
- **Methods**: 
  - `getSimulationResultForPersonalAccidents()` - Quote endpoint
  - `getPersonalAccidentsProfessions()` - Professions endpoint
  - `getPersonalAccidentsQuestions($professionId)` - Questions endpoint
- **Route**: `POST /simulate/acidentes-pessoais`
- **Frontend**: `resources/js/Components/Simulator/SimulatorPersonalAccidents.jsx`

---

## 5. Vida Habitação (VH) - SOAP WebService

### Endpoint
**SOAP** `https://online.realvidaseguros.pt/apiSimuladorRH/WsSimuladorRH.asmx`

### Purpose
Simulates a Vida Habitação insurance policy using SOAP WebService.

### Authentication
- **Type**: Username/Password in SOAP request
- Credentials: `RV_USERNAME_VH` / `RV_PASSWORD_VH`

### Request Format
- **Content-Type**: `text/xml; charset=utf-8`
- **SOAPAction**: `http://tempuri.org/Simular`
- **Method**: POST

### SOAP Request Structure
```xml
<?xml version="1.0" encoding="utf-8"?>
<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">
    <soap:Body>
        <Simular xmlns="http://tempuri.org/">
            <Usuario>username</Usuario>
            <Password>password</Password>
            <NumPessoas>1</NumPessoas>
            <CapitalEmDivida>amount</CapitalEmDivida>
            <Prazo>term</Prazo>
            <DataInicio>date</DataInicio>
            <Spread>spread</Spread>
            <Euribor>euribor</Euribor>
            <AtualizacaoCapital>true/false</AtualizacaoCapital>
        </Simular>
    </soap:Body>
</soap:Envelope>
```

### Response Format
**Success Response (200 OK):**
- SOAP XML response with simulation results

**Error Response:**
- SOAP fault or error message

### Implementation Location
- **File**: `app/Http/Controllers/SimulateController.php`
- **Method**: `getSimulationResultForVH()`
- **Route**: `POST /simulate/vida-habitacao`
- **Frontend**: `resources/js/Components/Simulator/SimulatorVH.jsx`

### Notes
- This API uses SOAP/XML instead of REST/JSON
- The SOAP structure may need adjustment based on actual API documentation

---

## Error Handling

### Error Codes (900-915)

All APIs return error codes in the range 900-915. The system automatically maps these to user-friendly Portuguese messages:

| Code | Message | Description |
|------|---------|-------------|
| 900 | Campo obrigatório não preenchido | Required field not filled |
| 901 | Campo inválido | Invalid field |
| 902 | Tamanho máximo excedido | Maximum length exceeded |
| 910 | Número total de items inválido ou vazio | Invalid or empty number of items |
| 911 | Número(s) de item inválido(s) | Invalid item number(s) |
| 912 | Valor fora dos parâmetros | Value out of bounds |
| 913 | Valor inferior ao esperado | Value lower than expected |
| 914 | Valor superior ao esperado | Value higher than expected |
| 915 | Valor duplicado | Duplicate value |

### Error Response Parsing

The `SimulateController` automatically:
1. Parses JSON error responses
2. Extracts error codes from response arrays
3. Maps error codes to Portuguese messages
4. Returns user-friendly error messages to the frontend

### Frontend Error Handling

All simulator components:
- Display error messages in alert dialogs
- Log errors to console for debugging
- Handle network errors gracefully

---

## Access Control

### Authentication
All simulator routes require authentication:
- **Middleware**: `auth`
- **Access**: All authenticated users
- **Routes**: All routes under `/simulate/*`

### Routes
- `GET /simulate` - Simulator index
- `GET /simulate/vida-pleno` - VP simulator
- `GET /simulate/vida-habitacao` - VH simulator
- `GET /simulate/saude` - Health simulator
- `GET /simulate/acidentes-pessoais` - Personal Accidents simulator
- `POST /simulate/vida-pleno` - VP simulation submission
- `POST /simulate/vida-habitacao` - VH simulation submission
- `POST /simulate/saude` - Health simulation submission
- `POST /simulate/acidentes-pessoais` - Personal Accidents simulation submission

---

## Logging

All API interactions are logged:
- Form data before processing
- Filtered/transformed payloads
- API responses (status and body)
- Errors with full stack traces

Logs can be found in Laravel's log files (typically `storage/logs/laravel.log`).

---

## Summary

### APIs Currently in Use:
1. ✅ **Authentication API** - `/authentication/authenticate`
2. ✅ **Full Life (VP) Simulation API** - `/sims/fulllife/8/71`
3. ✅ **Health Simulation API** - `/sims/health/aggregate/ext`
4. ✅ **Personal Accidents Simulation API** - `/sims/personal_accidents`
5. ✅ **Vida Habitação (VH) WebService** - SOAP endpoint

### Features:
- ✅ Multiple credential support (VP/Saúde/Acidentes vs VH)
- ✅ Error code mapping and user-friendly messages
- ✅ Date format handling and validation
- ✅ Comprehensive error handling
- ✅ Authentication required for all simulators
- ✅ Full logging of all API interactions

---

## Testing

To test the simulators:

1. Ensure environment variables are set correctly
2. Log in as an authenticated user
3. Navigate to the desired simulator route
4. Fill in the form with valid data
5. Submit and check the response

For debugging:
- Check `storage/logs/laravel.log` for detailed API interactions
- Check browser console for frontend errors
- Verify credentials are correct in `.env` file
