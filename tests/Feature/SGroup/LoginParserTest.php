<?php

declare(strict_types=1);

namespace Tests\Feature\SGroup;

use App\Services\SGroup\LoginParser;
use Tests\TestCase;

class LoginParserTest extends TestCase
{
    // Shaped like the real ones: long, with characters a copy can mangle.
    private const SID = 'eyJhbGci0iJIUzI1NiJ9.a%2Fb%3D%3D.Zx_-9q';

    private const XSRF = '467b63d5-0e25-4ebe-927c-ea79f694afa5';

    public function test_two_bare_values(): void
    {
        $this->assertLogin(self::SID.' '.self::XSRF);
    }

    public function test_values_carrying_their_names_and_separators(): void
    {
        $this->assertLogin('sessionId='.self::SID.'; xsrf-token='.self::XSRF.';');
        $this->assertLogin("'".self::SID."' \"".self::XSRF.'"');
    }

    public function test_a_whole_cookie_header_among_analytics_cookies(): void
    {
        $this->assertLogin('Cookie: _ga=GA1.1.1; cebs=1; sessionId='.self::SID.'; _sp_id.115a=x; xsrf-token='.self::XSRF);
    }

    public function test_a_whole_copy_as_curl(): void
    {
        $curl = "curl 'https://api.s-etukortti.fi/api/v1/receipts?startDate=2026-10-01&endDate=2026-10-31' \\\n"
            ."  -H 'accept: application/json, text/plain, */*' \\\n"
            ."  -b '_ga=GA1.1.2; sessionId=".self::SID.'; xsrf-token='.self::XSRF."' \\\n"
            ."  -H 'origin: https://www.s-etukortti.fi' \\\n"
            ."  -H 'x-csrf-token: ".self::XSRF."'";

        $login = $this->assertLogin($curl);

        // startDate=2026-10-01 in the URL is not a start date for the sync.
        $this->assertNull($login['from']);
    }

    public function test_a_start_date_as_a_word_of_its_own(): void
    {
        $login = $this->assertLogin(self::SID.' '.self::XSRF.' 2025-01-01');

        $this->assertSame('2025-01-01', $login['from']->toDateString());
    }

    public function test_the_xsrf_header_alone_is_enough(): void
    {
        $this->assertLogin("-b 'sessionId=".self::SID."' -H 'x-csrf-token: ".self::XSRF."'");
    }

    public function test_a_lone_value_is_not_a_login(): void
    {
        $this->assertNull((new LoginParser)->parse(self::SID));
        $this->assertNull((new LoginParser)->parse('a b c'));
    }

    /** @return array{session_id: string, xsrf_token: string, from: mixed} */
    private function assertLogin(string $text): array
    {
        $login = (new LoginParser)->parse($text);

        $this->assertNotNull($login, $text);
        $this->assertSame(self::SID, $login['session_id'], $text);
        $this->assertSame(self::XSRF, $login['xsrf_token'], $text);

        return $login;
    }
}
