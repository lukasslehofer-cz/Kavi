<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PacketaService
{
    protected $apiKey;
    protected $apiPassword;
    protected $senderId;
    protected $widgetKey;
    protected $apiUrl = 'https://www.zasilkovna.cz/api/rest';

    public function __construct()
    {
        $this->apiKey = config('services.packeta.api_key');
        $this->apiPassword = config('services.packeta.api_password');
        $this->senderId = config('services.packeta.sender_id');
        $this->widgetKey = config('services.packeta.widget_key');
    }

    /**
     * Get the widget key for Packeta widget initialization
     */
    public function getWidgetKey(): string
    {
        return $this->widgetKey;
    }

    /**
     * Get sender ID
     */
    public function getSenderId(): string
    {
        return $this->senderId;
    }

    /**
     * Create a packet/shipment in Packeta
     *
     * @param array $data Shipment data
     * @return array|null
     */
    public function createPacket(array $data): ?array
    {
        $country = strtoupper($data['country'] ?? 'CZ');
        
        // First attempt with phone number
        $result = $this->sendCreatePacketRequest($data, true);
        
        // If we got a phone validation error and country is CZ (phone not required),
        // retry without the phone number
        if ($result === null && isset($data['phone']) && !empty($data['phone'])) {
            $lastError = $this->lastApiError ?? [];
            
            if ($this->isPhoneValidationError($lastError) && $country === 'CZ') {
                Log::warning('Packeta phone validation failed, retrying without phone for CZ shipment', [
                    'order_number' => $data['order_number'] ?? 'N/A',
                    'original_phone' => $data['phone'],
                    'country' => $country,
                ]);
                
                $result = $this->sendCreatePacketRequest($data, false);
                
                if ($result !== null) {
                    Log::info('Packeta packet created successfully without phone number', [
                        'order_number' => $data['order_number'] ?? 'N/A',
                        'packet_id' => $result['id'],
                    ]);
                }
            }
        }
        
        return $result;
    }
    
    /**
     * Store the last API error for retry logic
     */
    protected ?array $lastApiError = null;
    
    /**
     * Check if the API error is a phone validation error
     *
     * @param array $error
     * @return bool
     */
    protected function isPhoneValidationError(array $error): bool
    {
        if (empty($error)) {
            return false;
        }
        
        // Check if fault type is PacketAttributesFault and phone is mentioned
        $fault = $error['fault'] ?? '';
        $detail = $error['detail'] ?? '';
        
        return $fault === 'PacketAttributesFault' && 
               (stripos($detail, 'phone') !== false || stripos($detail, 'telefon') !== false);
    }
    
    /**
     * Send the actual createPacket request to Packeta API
     *
     * @param array $data Shipment data
     * @param bool $includePhone Whether to include phone number in the request
     * @return array|null
     */
    protected function sendCreatePacketRequest(array $data, bool $includePhone = true): ?array
    {
        try {
            // Packeta API uses XML format with apiPassword as CHILD ELEMENT (not attribute!)
            $xml = new \SimpleXMLElement('<?xml version="1.0" encoding="utf-8"?><createPacket/>');
            
            // API password as child element (not attribute!)
            $xml->addChild('apiPassword', $this->apiPassword);
            
            $packetAttributes = $xml->addChild('packetAttributes');
            $packetAttributes->addChild('number', $data['order_number'] ?? '');
            $packetAttributes->addChild('name', $data['name']);
            $packetAttributes->addChild('surname', $data['surname'] ?? '');
            $packetAttributes->addChild('email', $data['email']);
            
            // Only add phone if requested and not empty
            if ($includePhone && !empty($data['phone'])) {
                $packetAttributes->addChild('phone', $data['phone']);
            }
            
            // Determine routing based on carrier type
            $country = strtoupper($data['country'] ?? 'CZ');
            $carrierId = $data['carrier_id'] ?? $this->getCarrierIdFromCountry($country);
            
            // Packeta own network carriers (use addressId only, no carrierPickupPoint)
            $packetaOwnCarriers = ['packeta', 'zpoint', '131', '7987', '4159', '4162', '4163', '13'];
            $isPacketaOwn = in_array($carrierId, $packetaOwnCarriers);
            
            if ($isPacketaOwn) {
                // Packeta own network (CZ, SK, etc.) - use addressId only
                // Widget v6 may return IDs with country prefix (e.g. "hu769"), but API expects just "769"
                $pointId = $data['packeta_point_id'];
                
                // Remove country prefix if present (e.g. "hu769" -> "769", "cz123" -> "123")
                if (preg_match('/^[a-z]{2}(\d+)$/i', $pointId, $matches)) {
                    $pointId = $matches[1];
                }
                
                $packetAttributes->addChild('addressId', $pointId);
                
                Log::info('Using Packeta own network structure', [
                    'country' => $country,
                    'carrier_id' => $carrierId,
                    'original_point_id' => $data['packeta_point_id'],
                    'cleaned_addressId' => $pointId,
                ]);
            } else {
                // External carriers (InPost, DHL, etc.) - use addressId (carrier ID) + carrierPickupPoint (point code)
                $carrierPickupPoint = $data['carrier_pickup_point'] ?? $data['packeta_point_id'];
                
                $packetAttributes->addChild('addressId', $carrierId);
                $packetAttributes->addChild('carrierPickupPoint', $carrierPickupPoint);
                
                Log::info('Using external carrier structure', [
                    'country' => $country,
                    'carrier_id' => $carrierId,
                    'carrierPickupPoint' => $carrierPickupPoint,
                ]);
            }
            
            $packetAttributes->addChild('value', number_format($data['value'], 2, '.', ''));
            $packetAttributes->addChild('weight', number_format($data['weight'], 2, '.', ''));
            $packetAttributes->addChild('eshop', $this->senderId);
            
            // Currency - required for international shipments
            $currency = $data['currency'] ?? 'CZK';
            $packetAttributes->addChild('currencyCode', $currency);
            
            // Package dimensions - required for external carriers
            // Note: Packeta API requires dimensions in millimeters (mm)
            if (isset($data['size']) && !empty($data['size'])) {
                $sizeElement = $packetAttributes->addChild('size');
                if (isset($data['size']['length'])) {
                    // Convert cm to mm (multiply by 10)
                    $lengthMm = $data['size']['length'] * 10;
                    $sizeElement->addChild('length', number_format($lengthMm, 0, '.', ''));
                }
                if (isset($data['size']['width'])) {
                    // Convert cm to mm (multiply by 10)
                    $widthMm = $data['size']['width'] * 10;
                    $sizeElement->addChild('width', number_format($widthMm, 0, '.', ''));
                }
                if (isset($data['size']['height'])) {
                    // Convert cm to mm (multiply by 10)
                    $heightMm = $data['size']['height'] * 10;
                    $sizeElement->addChild('height', number_format($heightMm, 0, '.', ''));
                }
                
                Log::info('Adding package dimensions', [
                    'length_cm' => $data['size']['length'] ?? 'N/A',
                    'width_cm' => $data['size']['width'] ?? 'N/A',
                    'height_cm' => $data['size']['height'] ?? 'N/A',
                    'length_mm' => isset($data['size']['length']) ? $data['size']['length'] * 10 : 'N/A',
                    'width_mm' => isset($data['size']['width']) ? $data['size']['width'] * 10 : 'N/A',
                    'height_mm' => isset($data['size']['height']) ? $data['size']['height'] * 10 : 'N/A',
                ]);
            }
            
            if (!empty($data['cod'])) {
                $packetAttributes->addChild('cod', number_format($data['cod'], 2, '.', ''));
            }
            
            // Poznámky (zákazníka ani interní) se do Packety záměrně nikdy neposílají.
            
            // Adult content flag (for international shipments with coffee/alcohol)
            if (!empty($data['adult_content'])) {
                $packetAttributes->addChild('adultContent', '1');
            }

            $xmlString = $xml->asXML();

            Log::info('Packeta API Request', [
                'url' => $this->apiUrl,
                // Heslo k API do logu nepatří, v samotném požadavku zůstává.
                'xml' => preg_replace('#<apiPassword>.*?</apiPassword>#s', '<apiPassword>***</apiPassword>', $xmlString),
                'is_packeta_own' => $isPacketaOwn,
                'is_external_carrier' => !$isPacketaOwn,
                'point_id' => $data['packeta_point_id'],
                'country' => $data['country'] ?? 'N/A',
                'include_phone' => $includePhone,
                'api_password_length' => strlen($this->apiPassword),
            ]);

            $response = Http::withHeaders([
                'Content-Type' => 'text/xml; charset=utf-8',
            ])->send('POST', $this->apiUrl, [
                'body' => $xmlString,
            ]);

            Log::info('Packeta API Response', [
                'status' => $response->status(),
                'successful' => $response->successful(),
                'body' => $response->body(),
            ]);

            if ($response->successful()) {
                // Parse XML response
                $responseXml = simplexml_load_string($response->body());
                
                if ($responseXml && $responseXml->getName() === 'response') {
                    $status = (string)$responseXml->status;
                    
                    if ($status === 'ok') {
                        // Clear any previous error
                        $this->lastApiError = null;
                        
                        return [
                            'id' => (string)$responseXml->result->id,
                            'barcode' => (string)$responseXml->result->barcode ?? null,
                        ];
                    } else {
                        // Extract detailed error info for phone validation check
                        $fault = (string)($responseXml->fault ?? 'Unknown error');
                        $detail = '';
                        
                        // Try to get phone-specific error from detail
                        if (isset($responseXml->detail->attributes->fault)) {
                            foreach ($responseXml->detail->attributes->fault as $attrFault) {
                                $name = (string)($attrFault->name ?? '');
                                $faultMsg = (string)($attrFault->fault ?? '');
                                if ($name === 'phone') {
                                    $detail = $faultMsg;
                                    break;
                                }
                            }
                        }
                        
                        // Store error for retry logic
                        $this->lastApiError = [
                            'fault' => $fault,
                            'detail' => $detail,
                        ];
                        
                        Log::error('Packeta API returned error', [
                            'status' => $status,
                            'fault' => $fault,
                            'detail' => $detail,
                            'full_response' => $response->body(),
                        ]);
                        return null;
                    }
                }
            }

            Log::error('Packeta API Error', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);
            return null;
        } catch (\Exception $e) {
            Log::error('Packeta Service Exception', [
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'data' => $data,
            ]);
            return null;
        }
    }

    /**
     * Get pickup point details by ID from v4 API
     * Note: This method may return large datasets and should be used with caution
     *
     * @param string $pointId
     * @return array|null
     */
    public function getPickupPoint(string $pointId): ?array
    {
        // Disabled due to memory issues - API returns too much data
        // Instead, we rely on country-based carrier ID mapping
        return null;
    }

    /**
     * Get tracking info for a packet (REST API - deprecated)
     *
     * @param string $packetId
     * @return array|null
     * @deprecated Use getPacketStatus() instead for reliable status checking
     */
    public function getTrackingInfo(string $packetId): ?array
    {
        try {
            $response = Http::withBasicAuth($this->apiKey, $this->apiPassword)
                ->get("{$this->apiUrl}/packets/{$packetId}");

            if ($response->successful()) {
                return $response->json();
            }

            return null;
        } catch (\Exception $e) {
            Log::error('Packeta Service Exception: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Get packet status via XML API
     * 
     * Status codes (from https://docs.packeta.com/docs/packet-tracking/status-codes):
     * - 1: received data (přijata data)
     * - 2: arrived (dorazila na pobočku)
     * - 3: prepared for departure (připravena k odeslání)
     * - 4: departed (na cestě mezi depoty)
     * - 5: ready for pickup (připravena k vyzvednutí, zákazník informován SMS)
     * - 6: handed to carrier (předána externímu dopravci)
     * - 7: delivered (vyzvednuta zákazníkem) ← DORUČENO
     * - 9: posted back (na cestě zpět k odesílateli)
     * - 10: returned (vrácena odesílateli) ← VRÁCENO
     * - 11: cancelled (zrušena)
     * - 12: collected (vyzvednuta, na cestě do depa)
     * - 999: unknown (neznámý stav)
     *
     * @param string $packetId
     * @return array|null Returns ['statusCode' => int, 'codeText' => string, 'isDelivered' => bool, 'isReturned' => bool] or null on error
     */
    public function getPacketStatus(string $packetId): ?array
    {
        try {
            // Build XML request for packetStatus
            $xml = new \SimpleXMLElement('<?xml version="1.0" encoding="utf-8"?><packetStatus/>');
            $xml->addChild('apiPassword', $this->apiPassword);
            $xml->addChild('packetId', $packetId);

            $xmlString = $xml->asXML();

            $response = Http::withHeaders([
                'Content-Type' => 'text/xml; charset=utf-8',
            ])->timeout(10)->send('POST', $this->apiUrl, [
                'body' => $xmlString,
            ]);

            if ($response->successful()) {
                $responseXml = simplexml_load_string($response->body());
                
                if ($responseXml && $responseXml->getName() === 'response') {
                    $status = (string)$responseXml->status;
                    
                    if ($status === 'ok') {
                        $statusCode = (int)($responseXml->result->statusCode ?? 0);
                        $codeText = (string)($responseXml->result->codeText ?? '');
                        
                        // Determine if delivered or returned based on status code
                        // Status 7 = delivered (picked up by customer)
                        // Status 10 = returned to sender
                        $isDelivered = $statusCode === 7;
                        $isReturned = $statusCode === 10;
                        
                        // Log the API response for audit trail
                        Log::info('Packeta packetStatus API response', [
                            'packet_id' => $packetId,
                            'status_code' => $statusCode,
                            'code_text' => $codeText,
                            'is_delivered' => $isDelivered,
                            'is_returned' => $isReturned,
                            'raw_response' => $response->body(),
                        ]);
                        
                        return [
                            'statusCode' => $statusCode,
                            'codeText' => $codeText,
                            'isDelivered' => $isDelivered,
                            'isReturned' => $isReturned,
                        ];
                    } else {
                        Log::warning('Packeta packetStatus API returned error', [
                            'packet_id' => $packetId,
                            'status' => $status,
                            'fault' => (string)($responseXml->fault ?? 'Unknown error'),
                        ]);
                        return null;
                    }
                }
            }

            Log::error('Packeta packetStatus API Error', [
                'packet_id' => $packetId,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);
            return null;
        } catch (\Exception $e) {
            Log::error('Packeta packetStatus Exception', [
                'packet_id' => $packetId,
                'message' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Check if a packet status code represents a delivered state
     * Status 7 = delivered (picked up by customer)
     *
     * @param int $statusCode
     * @return bool
     */
    public static function isDeliveredStatus(int $statusCode): bool
    {
        return $statusCode === 7;
    }

    /**
     * Check if a packet status code represents a returned state
     * Status 10 = returned to sender
     *
     * @param int $statusCode
     * @return bool
     */
    public static function isReturnedStatus(int $statusCode): bool
    {
        return $statusCode === 10;
    }

    /**
     * Get human-readable status text for a status code
     * Based on https://docs.packeta.com/docs/packet-tracking/status-codes
     *
     * @param int $statusCode
     * @return string
     */
    public static function getStatusText(int $statusCode): string
    {
        return match($statusCode) {
            1 => 'Přijata data',
            2 => 'Dorazila na pobočku',
            3 => 'Připravena k odeslání',
            4 => 'Na cestě',
            5 => 'Připravena k vyzvednutí',
            6 => 'Předána dopravci',
            7 => 'Doručena',
            9 => 'Na cestě zpět',
            10 => 'Vrácena odesílateli',
            11 => 'Zrušena',
            12 => 'Vyzvednuta (na cestě do depa)',
            14 => 'Celní odbavení',
            16 => 'Pokus o doručení',
            17 => 'Odmítnuto příjemcem',
            18 => 'Odmítnuto příjemcem',
            20 => 'Vypršela doba uložení',
            999 => 'Neznámý stav',
            default => 'Neznámý stav (' . $statusCode . ')',
        };
    }

    /**
     * Format pickup point address for display
     *
     * @param array $pointData
     * @return string
     */
    public function formatPickupPointAddress(array $pointData): string
    {
        $parts = [];
        
        if (!empty($pointData['street'])) {
            $parts[] = $pointData['street'];
        }
        
        if (!empty($pointData['city'])) {
            $cityPart = $pointData['city'];
            if (!empty($pointData['zip'])) {
                $cityPart = $pointData['zip'] . ' ' . $cityPart;
            }
            $parts[] = $cityPart;
        }

        return implode(', ', $parts);
    }

    /**
     * Get available carriers (PUDOs) for a country
     * Documentation: https://docs.packeta.com/docs/pudo-delivery/carriers-pudos
     * 
     * NOTE: Due to large API responses causing timeouts and memory issues,
     * this method is disabled and returns empty array to force use of default carriers.
     *
     * @param string $countryCode ISO 3166-1 alpha-2 country code (e.g. 'CZ', 'SK')
     * @return array Array of available carriers with their details
     */
    public function getCarriersForCountry(string $countryCode): array
    {
        // DISABLED: Packeta v4 API returns too much data (20-30MB) causing timeouts and memory issues
        // Using default carriers instead for better performance and reliability
        
        Log::info('Packeta carriers requested - using default carriers', [
            'country' => $countryCode,
            'reason' => 'API disabled due to large response size',
        ]);
        
        return [];
        
        /* ORIGINAL CODE - DISABLED DUE TO API ISSUES
        try {
            // Packeta v4 API endpoint for branches
            $response = Http::timeout(5)->get("https://www.zasilkovna.cz/api/v4/{$this->apiKey}/branch.json", [
                'country' => strtoupper($countryCode),
            ]);

            if ($response->successful()) {
                $data = $response->json();
                
                // Group carriers by ID
                $carriers = [];
                if (isset($data['carriers'])) {
                    foreach ($data['carriers'] as $carrier) {
                        $carrierName = $carrier['name'] ?? '';
                        
                        // Filter out Home Delivery (HD) carriers - we only deliver to pick-up points and boxes
                        if (stripos($carrierName, ' HD') !== false || 
                            stripos($carrierName, 'Home Delivery') !== false ||
                            stripos($carrierName, 'domů') !== false) {
                            continue;
                        }
                        
                        $carriers[$carrier['id']] = [
                            'id' => $carrier['id'],
                            'name' => $carrierName,
                            'country' => $carrier['country'] ?? $countryCode,
                        ];
                    }
                }
                
                // Sort carriers alphabetically by name
                usort($carriers, function($a, $b) {
                    return strcasecmp($a['name'], $b['name']);
                });
                
                return $carriers;
            }

            Log::warning('Packeta PUDOs API request failed', [
                'country' => $countryCode,
                'status' => $response->status(),
            ]);
            
            return [];
        } catch (\Exception $e) {
            Log::error('Packeta PUDOs API Error', [
                'country' => $countryCode,
                'message' => $e->getMessage(),
            ]);
            return [];
        }
        */
    }

    /**
     * Get all pickup points for a specific carrier
     * 
     * DEPRECATED: This method can cause memory issues with large carrier networks.
     * Use Packeta Widget on frontend instead for pickup point selection.
     *
     * @param string $carrierId Carrier ID (e.g. 'zpoint', '131', etc.)
     * @param string $countryCode Country code
     * @return array Array of pickup points
     */
    public function getPickupPointsForCarrier(string $carrierId, string $countryCode): array
    {
        // Disabled due to potential memory issues with large API responses
        // Use Packeta Widget on frontend for pickup point selection instead
        return [];
    }

    /**
     * Get default carriers for common countries
     * These are fallback values if PUDOs API is not available
     * NOTE: Only pick-up points and boxes, NO home delivery (HD) carriers
     *
     * @return array
     */
    public static function getDefaultCarriers(): array
    {
        return [
            'CZ' => [
                ['id' => 'packeta', 'name' => 'Packeta PP'],
                ['id' => 'zpoint', 'name' => 'Z-BOX'],
            ],
            'SK' => [
                ['id' => '131', 'name' => 'Packeta PP'],
                ['id' => '7987', 'name' => 'Packeta Z-Point PP'],
            ],
            'PL' => [
                ['id' => '3060', 'name' => 'InPost Paczkomaty'],
                ['id' => '8571', 'name' => 'Packeta PP'],
            ],
            'HU' => [
                ['id' => '4159', 'name' => 'Packeta PP'],
                ['id' => '4161', 'name' => 'Hungarian Post Box'],
            ],
            'DE' => [
                ['id' => '3294', 'name' => 'DHL Paketshop'],
                ['id' => '10779', 'name' => 'Hermes Paketshop'],
            ],
            'AT' => [
                ['id' => '4161', 'name' => 'Österreichische Post'],
                ['id' => '13', 'name' => 'Packeta PP'],
            ],
            'RO' => [
                ['id' => '4162', 'name' => 'Packeta PP'],
                ['id' => '8794', 'name' => 'Sameday Box'],
            ],
        ];
    }

    /**
     * Determine if pickup point is a Carrier PUDO (international) or Packeta PUDO (CZ)
     * 
     * @param string $pointId
     * @return bool
     */
    private function isCarrierPickupPoint(string $pointId): bool
    {
        // Packeta CZ points typically have lower IDs (under 100000)
        // Carrier points (international) have higher IDs (usually 6+ digits)
        // This is a heuristic - ideally we'd check against the carrier/country data
        
        if (!is_numeric($pointId)) {
            return true; // Non-numeric IDs are typically carrier points
        }
        
        $numericId = (int)$pointId;
        
        // CZ Packeta points are typically below 100000
        return $numericId > 100000;
    }

    /**
     * Get carrier ID based on country code
     * 
     * @param string $countryCode
     * @return string
     */
    private function getCarrierIdFromCountry(string $countryCode): string
    {
        // Fallback carrier IDs for each country - PICKUP POINTS ONLY (no HD!)
        // These are used when widget doesn't provide carrierId (Packeta own network)
        $carrierMap = [
            'CZ' => 'packeta',  // CZ Zásilkovna PP
            'SK' => '131',      // SK Packeta PP
            'PL' => '3060',     // PL InPost Paczkomaty Box
            'HU' => '4539',     // HU Maďarská pošta PP (NOT 4159 which is HD!)
            'DE' => '6828',     // DE Hermes PP
            'AT' => '13',       // AT Packeta PP
            'RO' => '4162',     // RO Packeta PP
            'SI' => '4163',     // SI Packeta PP
        ];

        return $carrierMap[strtoupper($countryCode)] ?? 'packeta';
    }
}


