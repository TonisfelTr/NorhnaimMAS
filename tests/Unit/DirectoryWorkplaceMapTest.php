<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\DirectoryWorkplaceMap;
use PHPUnit\Framework\TestCase;

final class DirectoryWorkplaceMapTest extends TestCase
{
    private const ADDRESS = 'Томская обл, г Северск, ул 40 лет Октября, д 12';

    private function parameters(string $url): array
    {
        self::assertSame('https', parse_url($url, PHP_URL_SCHEME));
        self::assertSame('yandex.ru', parse_url($url, PHP_URL_HOST));
        self::assertSame('/map-widget/v1/', parse_url($url, PHP_URL_PATH));
        parse_str(parse_url($url, PHP_URL_QUERY), $params);

        return $params;
    }

    public function test_coordinates_center_the_widget_and_its_single_marker_on_the_same_building(): void
    {
        $map = new DirectoryWorkplaceMap();
        $params = $this->parameters($map->url(self::ADDRESS, '56.6035810', '84.8851850'));
        self::assertSame([
            'll' => '84.885185,56.603581',
            'z' => '17',
            'whatshere' => ['point' => '84.885185,56.603581', 'zoom' => '17'],
        ], $params);
        self::assertSame('15,0', $this->parameters($map->url('', 0, 15))['ll']);
        self::assertSame('0,-34.5', $this->parameters($map->url('', -34.5, 0))['ll']);
    }

    public function test_missing_invalid_and_unset_coordinates_use_the_full_address_with_a_close_zoom(): void
    {
        $map = new DirectoryWorkplaceMap();
        $address = self::ADDRESS . ', корпус 1 & 2';
        foreach ([[null, null], [null, 84], [56, ''], ['invalid', 84], [0, 0], [91, 84],
            [56, -181], [INF, 84], [56, NAN], [[], 2]] as [$lat, $lon]) {
            self::assertSame(['mode' => 'search', 'text' => $address, 'z' => '17'],
                $this->parameters($map->url($address, $lat, $lon)));
        }
        self::assertNull($map->url('   '));
        self::assertNull($map->url('', null, 84));
    }

    public function test_address_comparison_preserves_house_numbers_site_types_and_towns(): void
    {
        self::assertTrue(DirectoryWorkplaceMap::sameAddress(self::ADDRESS,
            '  ТОМСКАЯ область, г. Северск, улица 40 лет Октября, дом 12  '));
        foreach (['д 12А', 'д 12/1', 'д 12 корп 1', 'д 12 стр 1'] as $house) {
            self::assertFalse(DirectoryWorkplaceMap::sameAddress(self::ADDRESS, str_replace('д 12', $house, self::ADDRESS)));
        }
        self::assertFalse(DirectoryWorkplaceMap::sameAddress(self::ADDRESS, str_replace('Северск', 'Томск', self::ADDRESS)));
        self::assertFalse(DirectoryWorkplaceMap::sameAddress(self::ADDRESS, str_replace('ул ', 'пер ', self::ADDRESS)));
        self::assertFalse(DirectoryWorkplaceMap::sameAddress('', ' '));
    }
}
