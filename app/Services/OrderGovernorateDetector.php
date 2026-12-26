<?php

namespace App\Services;

/**
 * Finds the governorate outside Cairo and Giza written in the shipping address of a new order,
 * by its own name or by the name of one of its cities.
 * A doubtful address gives null: a wrong governorate would move the order out of the main
 * list of the delivery app, while a missed one is still set by staff as before.
 */
class OrderGovernorateDetector
{
    /** @var array<string, string>|null normalized name of the governorate or one of its cities => governorate */
    private ?array $spellings = null;

    public function detect(object|array|string|null $shippingAddress): ?string
    {
        if (is_string($shippingAddress)) {
            $shippingAddress = json_decode($shippingAddress);
        }

        $city = $this->normalize(text: (string)data_get($shippingAddress, 'city'));
        $address = $this->normalize(text: (string)data_get($shippingAddress, 'address'));

        // "محافظة X" typed by the customer is trusted even when the map pin was left on Cairo.
        $mentions = $this->findMentions(text: $address, onlyAfterGovernorateWord: true);
        if (empty($mentions) && !$this->isGreaterCairoCity(city: $city)) {
            $mentions = $this->findMentions(text: $city);
            if (empty($mentions) && !$this->containsAny(text: $address, names: config('order_regions.greater_cairo_names'))) {
                $mentions = $this->findMentions(text: $address);
            }
        }

        if (count($mentions) !== 1 || $this->isDeliveredWithCairo(governorate: $mentions[0], text: $city . ' ' . $address)) {
            return null;
        }

        return $mentions[0];
    }

    /**
     * Order columns to update when staff edit the shipping address; empty when the governorate stays as it is.
     * A governorate staff chose by hand is kept until the edited address names another one.
     *
     * @param array<string, mixed> $newAddress
     * @return array{}|array{governorate: string|null, area: null}
     */
    public function getChangesForEditedAddress(object|array|null $oldAddress, array $newAddress, ?string $currentGovernorate): array
    {
        $oldText = data_get($oldAddress, 'address');
        $newText = data_get($newAddress, 'address');
        if ($oldText === $newText && data_get($oldAddress, 'city') === data_get($newAddress, 'city')) {
            return [];
        }

        // A name staff just typed counts even when the city of the map pin was left as it was.
        $oldTypedGovernorate = $this->detect(shippingAddress: ['address' => $oldText]);
        $newTypedGovernorate = $this->detect(shippingAddress: ['address' => $newText]);
        $isNewlyTyped = $newTypedGovernorate !== null && $newTypedGovernorate !== $oldTypedGovernorate;

        $oldGovernorate = $this->detect(shippingAddress: $oldAddress);
        $newGovernorate = $isNewlyTyped ? $newTypedGovernorate : $this->detect(shippingAddress: $newAddress);

        $cameFromOldAddress = in_array($currentGovernorate, [null, $oldGovernorate, $oldTypedGovernorate], true);
        $namesAnotherGovernorate = $newGovernorate !== null && $newGovernorate !== $oldGovernorate;
        if ($newGovernorate === $currentGovernorate || (!$cameFromOldAddress && !$namesAnotherGovernorate)) {
            return [];
        }

        return ['governorate' => $newGovernorate, 'area' => null];
    }

    /**
     * @return array<int, string> the different governorates named in the text, street and road names left out
     */
    private function findMentions(string $text, bool $onlyAfterGovernorateWord = false): array
    {
        $prefix = $onlyAfterGovernorateWord ? '(?<=محافظه )' : '(?<![\p{L}\p{N}])';
        $roadWords = array_map($this->normalize(...), config('order_regions.place_words_before_governorate_names'));

        $mentions = [];
        foreach ($this->getSpellings() as $spelling => $governorate) {
            preg_match_all('/' . $prefix . 'ب?' . preg_quote($spelling, '/') . '(?![\p{L}\p{N}])(?! (?:الصحراوي|الزراعي|desert|road|rd|street|st)\b)/u', $text, $matches, PREG_OFFSET_CAPTURE);
            foreach ($matches[0] as [, $offset]) {
                $wordsBefore = explode(' ', rtrim(substr($text, 0, $offset)));
                $previousWord = array_pop($wordsBefore);
                // "طريق مصر السويس", "طريق القاهرة الإسكندرية"
                if (in_array($previousWord, ['مصر', 'القاهره', 'القطاميه'], true) && !empty($wordsBefore)) {
                    $previousWord = array_pop($wordsBefore);
                }
                if (!in_array($previousWord, $roadWords, true)) {
                    $mentions[] = $governorate;
                }
            }
        }

        return array_values(array_unique($mentions));
    }

    public function isGreaterCairoCity(?string $city): bool
    {
        $city = $this->normalize(text: (string)$city);

        return $this->containsAny(text: $city, names: config('order_regions.greater_cairo_names'))
            || in_array($city, array_map($this->normalize(...), array_merge(...array_values(config('order_regions.greater_cairo')))), true);
    }

    public function namesGreaterCairo(?string $text): bool
    {
        return $this->containsAny(text: $this->normalize(text: (string)$text), names: config('order_regions.greater_cairo_names'));
    }

    /**
     * Towns of another governorate that pay the Cairo delivery price; their orders still keep their governorate.
     */
    public function isNextToCairo(object|array $shippingAddress): bool
    {
        $text = $this->normalize(text: data_get($shippingAddress, 'city') . ' ' . data_get($shippingAddress, 'address'));

        return $this->containsAny(text: $text, names: config('order_regions.towns_with_cairo_delivery_price'));
    }

    /**
     * Cities like El Obour belong to another governorate but are delivered as areas of Greater Cairo.
     */
    private function isDeliveredWithCairo(string $governorate, string $text): bool
    {
        return $this->containsAny(text: $text, names: config('order_regions.cities_delivered_with_cairo')[$governorate] ?? []);
    }

    /**
     * @param array<int, string> $names
     */
    private function containsAny(string $text, array $names): bool
    {
        foreach ($names as $name) {
            if (str_contains(' ' . $text . ' ', ' ' . $this->normalize(text: $name) . ' ')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, string>
     */
    private function getSpellings(): array
    {
        if ($this->spellings === null) {
            $this->spellings = [];
            foreach (config('order_regions.governorates') as $governorate) {
                $names = [$governorate, ...(config('order_regions.governorate_spellings')[$governorate] ?? []), ...(config('order_regions.governorate_cities')[$governorate] ?? [])];
                foreach ($names as $spelling) {
                    $this->spellings[$this->normalize(text: $spelling)] = $governorate;
                }
            }
        }

        return $this->spellings;
    }

    /**
     * Lowercase words split by single spaces, with the Arabic letters people mix up written one way.
     */
    private function normalize(string $text): string
    {
        $text = preg_replace('/[\x{064B}-\x{0652}\x{0640}]/u', '', mb_strtolower(mb_scrub($text)));
        $text = strtr($text, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ى' => 'ي', 'ة' => 'ه']);

        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text));
    }
}
