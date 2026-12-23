<?php
/**
 * CCShipmentBuilder — OpenCart port
 * Accurate port of class-cc-shipment-builder.php (WooCommerce plugin)
 * Replaces WC_Order with CCOrderAdapter, WP_Error with string|true returns,
 * get_option() with $settings array, CC_City_Scope with CCCityScope
 * PHP 7.2+ syntax (no typed properties / true type) - the original failed on PHP 8.0/8.1.
 */

namespace Opencart\Extension\Couriercenter\Library;

class CCShipmentBuilder {

    const SERVICE_CODES = [
        'next_day'    => '211',
        'same_day_3h' => '031',
        'same_day_5h' => '051',
    ];

    const DEFAULT_WEIGHT_KG = 1.0;

    /** @var CCOrderAdapter */
    private $order;
    /** @var array */
    private $settings;
    /** @var int */
    private $parcel_count;

    /**
     * @param CCOrderAdapter $order
     * @param array $settings Keys: user_alias, credential_value, api_key, billing_account,
     *                               shipper_name, shipper_address, shipper_postal, shipper_city,
     *                               shipper_phone, shipper_station (derived from postcode)
     * @param int $parcel_count
     */
    public function __construct(CCOrderAdapter $order, array $settings, int $parcel_count = 1) {
        $this->order        = $order;
        $this->settings     = $settings;
        $this->parcel_count = max(1, $parcel_count);
    }

    /**
     * Validate required settings
     *
     * @return true|string Returns true on success, error message string on failure
     */
    public function validate_settings() {
        $required = [
            'user_alias'      => 'User Alias',
            'credential_value'=> 'Credential Value',
            'api_key'         => 'API Key',
            'billing_account' => 'Carrier Billing Account',
            'shipper_name'    => 'Επωνυμία αποστολέα',
            'shipper_address' => 'Διεύθυνση αποστολέα',
            'shipper_postal'  => 'ΤΚ αποστολέα',
            'shipper_city'    => 'Πόλη αποστολέα',
            'shipper_phone'   => 'Τηλέφωνο αποστολέα',
        ];
        $missing = [];
        foreach ($required as $key => $label) {
            if (empty($this->settings[$key])) $missing[] = $label;
        }
        if ($missing && $this->shipper_account() !== (string)$this->settings['billing_account']) {
            return 'Το σημείο αποστολής ' . $this->shipper_account() . ' δεν έχει στοιχεία αποστολέα — κάνε «Test & Auto-fill» στον υποκωδικό στις ρυθμίσεις.';
        }
        if ($missing) return 'Λείπουν ρυθμίσεις: ' . implode(', ', $missing);
        return true;
    }

    /**
     * Validate the order (consignee data, weight/dimension limits)
     *
     * @return true|string Returns true on success, error message string on failure
     */
    public function validate_order() {
        $first    = $this->order->get_billing_first_name();
        $last     = $this->order->get_billing_last_name();
        $address  = $this->order->get_billing_address_1();
        $city     = $this->order->get_billing_city();
        $postcode = $this->order->get_billing_postcode();
        $phone    = $this->order->get_billing_phone();

        if (empty($first) && empty($last)) return 'Λείπει το όνομα παραλήπτη.';
        if (empty($address))               return 'Λείπει η διεύθυνση παραλήπτη.';
        if (empty($city))                  return 'Λείπει η πόλη παραλήπτη.';
        if (empty($postcode))              return 'Λείπει ο ΤΚ παραλήπτη.';
        if (empty($phone))                 return 'Λείπει το τηλέφωνο παραλήπτη.';

        // Greece: 5 digits. Abroad every country has its own format (Cyprus 1065, UK SW1A2AA, Portugal
        // 1000-001): letters, digits, space and dash only (1.1.6).
        if ($this->is_greece()) {
            if (!preg_match('/^\d{5}$/', $postcode)) {
                return 'Μη έγκυρος ΤΚ παραλήπτη. Πρέπει να είναι 5 ψηφία (π.χ. 12241).';
            }
        } elseif (!preg_match('/^[A-Za-z0-9][A-Za-z0-9 \-]{1,11}$/', $postcode)) {
            return 'Μη έγκυρος ΤΚ παραλήπτη για ' . $this->order->get_country_name() . '.';
        }

        $weight = $this->get_order_weight();
        if ($weight > 30) {
            return sprintf('Το βάρος (%.1f kg) υπερβαίνει το μέγιστο των 30 kg ανά τεμάχιο.', $weight);
        }

        $dimensions = $this->get_order_dimensions();
        if (!empty($dimensions)) {
            $l = (float)$dimensions['length'];
            $w = (float)$dimensions['width'];
            $h = (float)$dimensions['height'];

            if (max($l, $w, $h) > 180) {
                return sprintf('Η μεγαλύτερη πλευρά (%.0f cm) υπερβαίνει το μέγιστο των 180 cm.', max($l, $w, $h));
            }
            $girth = $l + 2 * ($w + $h);
            if ($girth > 300) {
                return sprintf('Ο συνολικός όγκος αποστολής (%.0f cm) υπερβαίνει το μέγιστο. Επικοινωνήστε με την Courier Center.', $girth);
            }
        }

        $country = $this->order->get_billing_country();
        if ($country !== 'GR' && $this->is_cod()) {
            return 'Η αντικαταβολή δεν επιτρέπεται για αποστολές εξωτερικού.';
        }

        return true;
    }

    /**
     * Voucher options per delivery country. BOX NOW: Greece and Cyprus (Cyprus only with a locker from the map
     * and a Cypriot mobile). Same day and pickup from a Courier Center station: only inside Greece.
     *
     * @param string $locker_country country of the chosen locker; '' = Greece (orders before 1.2.0)
     * @return true|string
     */
    public function validate_options(string $service_type, bool $boxnow, bool $at_station = false, string $locker_id = '', string $locker_country = '') {
        $country = $this->order->get_billing_country();
        if ($boxnow && $at_station) {
            return 'Διάλεξε ένα από τα δύο: BOX NOW Locker ή παραλαβή από κατάστημα.';
        }
        if ($boxnow && in_array($country, self::BOXNOW_COUNTRIES, true)) {
            if ($locker_id !== '' && ($locker_country !== '' ? $locker_country : 'GR') !== $country) {
                return 'Το BOX NOW locker της παραγγελίας δεν είναι στη χώρα παράδοσης (' . $this->order->get_country_name() . '). Διάλεξε ξανά locker από τον χάρτη.';
            }
            if ($country === 'CY' && $locker_id === '') {
                return 'Για BOX NOW στην Κύπρο διάλεξε locker από τον χάρτη. Η «Αυτόματη εύρεση» ισχύει μόνο για Ελλάδα.';
            }
            if ($country === 'CY' && self::cyprusMobile($this->order->get_billing_phone()) === '') {
                return 'Για BOX NOW στην Κύπρο χρειάζεται κυπριακό κινητό παραλήπτη (π.χ. 99123456).';
            }
        }
        if ($this->is_greece()) {
            return true;
        }
        if ($at_station) {
            return 'Η παραλαβή από κατάστημα Courier Center ισχύει μόνο εντός Ελλάδας.';
        }
        if ($boxnow && !in_array($country, self::BOXNOW_COUNTRIES, true)) {
            return 'Το BOX NOW δεν είναι διαθέσιμο για αποστολές εξωτερικού (' . $this->order->get_country_name() . '). Πατήστε «Αφαίρεση BOX NOW» και δημιουργήστε κανονικό voucher.';
        }
        if ($service_type !== 'next_day') {
            return 'Η αυθημερόν παράδοση ισχύει μόνο εντός Ελλάδας.';
        }
        return true;
    }

    /** Countries with BOX NOW lockers that the API accepts. */
    const BOXNOW_COUNTRIES = ['GR', 'CY'];

    /** Cypriot mobile as the API wants it (35799123456), or '' when it is not one. */
    public static function cyprusMobile($phone): string {
        $digits = (string)preg_replace('/^00/', '', (string)preg_replace('/\D+/', '', (string)$phone));
        if (strlen($digits) === 11 && strpos($digits, '357') === 0) {
            $digits = substr($digits, 3);
        }
        return preg_match('/^9\d{7}$/', $digits) ? '357' . $digits : '';
    }

    private function is_greece(): bool {
        return $this->order->get_billing_country() === 'GR';
    }

    /**
     * Build the full payload for POST /api/Shipment
     *
     * @param string $service_type 'next_day' | 'same_day_3h' | 'same_day_5h'
     * @param bool   $boxnow       Whether to use BOX NOW locker delivery
     * @param string $return_option 'none' | 'optional' | 'mandatory'
     * @param bool   $at_station   Pickup from a Courier Center station (the API finds it from the postcode)
     */
    public function build_payload(string $service_type = 'next_day', bool $boxnow = false, string $return_option = 'none', bool $at_station = false): array {
        // The ΕΝΤΟΣ/ΕΚΤΟΣ ΠΟΛΗΣ table holds Greek postcodes: a foreign one may match (Berlin 10557 = Athens
        // 105 57). Abroad → 211; the API routes it (e.g. DHL).
        if (!$this->is_greece()) {
            $basic_service = '211';
        } elseif ($service_type === 'next_day' && !empty($this->settings['shipper_station'])) {
            $result        = CCCityScope::resolve_next_day_service(
                $this->settings['shipper_station'],
                $this->order->get_billing_postcode()
            );
            $basic_service = $result['service_code'];
        } else {
            $basic_service = self::SERVICE_CODES[$service_type] ?? '211';
        }

        $payload = [
            'Context'      => [
                'UserAlias'       => $this->settings['user_alias'],
                'CredentialValue' => $this->settings['credential_value'],
                'ApiKey'          => $this->settings['api_key'],
            ],
            'shipmentDate' => date('Y-m-d'),
            'comments'     => $this->build_comments(),
            'Requestor'    => [
                'CarrierBillingAccount' => $this->requestor_account(),
            ],
            'Shipper'      => [
                'CarrierBillingAccount' => $this->shipper_account(),
                'CompanyName'           => $this->settings['shipper_name'],
                'ContactName'           => $this->settings['shipper_name'],
                'Address'               => $this->settings['shipper_address'],
                'City'                  => $this->settings['shipper_city'],
                'Area'                  => $this->settings['shipper_city'],
                'ZipCode'               => $this->settings['shipper_postal'],
                'Country'               => 'GR',
                'Mobile1'               => $this->settings['shipper_phone'],
            ],
            'Consignee'    => $this->build_consignee(),
            'BillTo'       => 'Requestor',
            'BasicService' => $basic_service,
            'Reference1'   => 'OC-' . $this->order->get_id(),
            'NoOfItems'    => $this->parcel_count,
            'Items'        => $this->build_items(),
        ];

        if ($this->is_cod()) {
            $payload['CODs'] = [[
                'Type'   => 'Cash',
                'Amount' => ['Currency' => 'EUR', 'Value' => $this->order->get_total()],
            ]];
        }

        if ($boxnow) {
            // BOX NOW: locker code would come from order meta / session data
            $payload['LockerDeliveryInfo'] = ['Prefix' => 'BOXNOW'];
            if ($payload['Consignee']['Country'] === 'CY') {
                $payload['Consignee']['Mobile1'] = self::cyprusMobile($payload['Consignee']['Mobile1']) ?: $payload['Consignee']['Mobile1'];
            }
        } elseif ($at_station) {
            $payload['IsDeliveryAtStation'] = true;
        }

        if ($return_option === 'mandatory') {
            $payload['IsMandatoryPickup'] = true;
            $payload['GenerateReturnAWB'] = true;
        } elseif ($return_option === 'optional') {
            $payload['IsMandatoryPickup'] = false;
            $payload['GenerateReturnAWB'] = true;
        }

        return $payload;
    }

    /**
     * Send the voucher from a pickup point (CCPickupPoints::get_point()): the point's code goes to
     * Shipper.CarrierBillingAccount (the API then uses that account's sender/pickup data), the billing
     * code to Requestor. Without this call the payload is the one of the main account.
     */
    public function use_pickup_point(array $point): void {
        $this->settings['shipper_account']   = (string)($point['code'] ?? '');
        $this->settings['requestor_account'] = (string)($point['requestor'] ?? ($point['code'] ?? ''));
        foreach (['name' => 'shipper_name', 'address' => 'shipper_address', 'postal' => 'shipper_postal', 'city' => 'shipper_city'] as $from => $to) {
            $this->settings[$to] = (string)($point[$from] ?? '');
        }
        // The API uses the sub-code's own phone anyway: the main phone is enough to pass validation.
        if (trim((string)($point['phone'] ?? '')) !== '') {
            $this->settings['shipper_phone'] = (string)$point['phone'];
        }
        $this->settings['shipper_station'] = CCCityScope::get_station_for_postcode((string)($point['postal'] ?? ''));
    }

    public function shipper_account(): string {
        $v = (string)($this->settings['shipper_account'] ?? '');
        return $v !== '' ? $v : (string)$this->settings['billing_account'];
    }

    public function requestor_account(): string {
        $v = (string)($this->settings['requestor_account'] ?? '');
        return $v !== '' ? $v : (string)$this->settings['billing_account'];
    }

    /**
     * Voucher comments: only the customer's checkout note (whitespace collapsed, max 200 chars). The
     * order number is not repeated here - it already travels in Reference1 (OC-<id>), as in WooCommerce.
     */
    private function build_comments(): string {
        $note = trim((string)preg_replace('/\s+/u', ' ', $this->order->get_customer_note()));
        if ($note === '') {
            return '';
        }
        return function_exists('mb_substr') ? mb_substr($note, 0, 200, 'UTF-8') : substr($note, 0, 200);
    }

    /**
     * The consignee address as it is sent: address 1 + address 2, plus the street number when the shop keeps
     * it in a separate address custom field (setting street_number_field = custom_field_id) and it is not
     * already a whole word of the address ("15" is not found in "Βενιζέλου 155").
     */
    public function get_consignee_address(): string {
        $address = trim($this->order->get_billing_address_1() . ' ' . $this->order->get_billing_address_2());
        $number = $this->order->get_custom_field_value($this->settings['street_number_field'] ?? '');
        if ($number !== '' && !preg_match('/(^|\s)' . preg_quote($number, '/') . '(\s|$)/u', $address)) {
            $address = trim($address . ' ' . $number);
        }
        return $address;
    }

    /** "Οδός 5, Πόλη 12345": the address as it will be sent (for the order panel). */
    public function get_consignee_address_preview(): string {
        $preview = trim($this->get_consignee_address() . ', ' . $this->order->get_billing_city() . ' ' . $this->order->get_billing_postcode(), ', ');
        // Abroad: the country too, so the merchant sees it before the voucher
        return $this->is_greece() ? $preview : $preview . ', ' . $this->order->get_country_name();
    }

    private function build_consignee(): array {
        $first   = $this->order->get_billing_first_name();
        $last    = $this->order->get_billing_last_name();
        $name    = trim($first . ' ' . $last);
        $company = $this->order->get_billing_company() ?: $name;

        $address = $this->get_consignee_address();

        $country = $this->order->get_billing_country() ?: 'GR';

        return [
            'CompanyName' => $company,
            'ContactName' => $name,
            'Address'     => $address,
            'City'        => $this->order->get_billing_city(),
            'Area'        => $this->order->get_billing_city(),
            'ZipCode'     => $this->order->get_billing_postcode(),
            'Country'     => $country,
            'CountryCode' => $country,
            'Mobile1'     => $this->order->get_billing_phone(),
        ];
    }

    private function build_items(): array {
        $dimensions = $this->get_order_dimensions();
        $weight     = $this->get_order_weight();

        $item = [
            'GoodsType'        => 'NoDocs',
            'Content'          => 'ΔΕΜΑΤΑ',
            'IsDangerousGoods' => false,
            'IsDryIce'         => false,
            'IsFragile'        => false,
            'Weight'           => ['Unit' => 'kg', 'Value' => $weight],
        ];

        if (!empty($dimensions)) {
            $item['Length'] = ['Unit' => 'cm', 'Value' => (float)$dimensions['length']];
            $item['Width']  = ['Unit' => 'cm', 'Value' => (float)$dimensions['width']];
            $item['Height'] = ['Unit' => 'cm', 'Value' => (float)$dimensions['height']];
        }

        return array_fill(0, $this->parcel_count, $item);
    }

    private function get_order_weight(): float {
        $weight = 0.0;
        foreach ($this->order->get_items() as $product) {
            $w   = (float)($product['weight'] ?? 0);
            $qty = (int)($product['quantity'] ?? 1);
            $weight += $w * $qty;
        }
        return $weight > 0 ? $weight : self::DEFAULT_WEIGHT_KG;
    }

    private function get_order_dimensions(): array {
        foreach ($this->order->get_items() as $product) {
            $l = (float)($product['length'] ?? 0);
            $w = (float)($product['width']  ?? 0);
            $h = (float)($product['height'] ?? 0);
            if ($l > 0 && $w > 0 && $h > 0) {
                return ['length' => $l, 'width' => $w, 'height' => $h];
            }
        }
        return [];
    }

    private function is_cod(): bool {
        return $this->order->is_cod();
    }
}
