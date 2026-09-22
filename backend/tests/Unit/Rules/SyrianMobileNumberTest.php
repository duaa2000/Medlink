<?php

namespace Tests\Unit\Rules;

use App\Rules\SyrianMobileNumber;
use PHPUnit\Framework\TestCase;

class SyrianMobileNumberTest extends TestCase
{
    private const ERROR_MESSAGE = 'رقم الهاتف غير صحيح، يجب أن يكون رقم سوري فعال.';

    private function fails(mixed $value): bool
    {
        $failed = false;

        (new SyrianMobileNumber())->validate('phone', $value, function (string $message) use (&$failed) {
            $failed = true;
            $this->assertSame(self::ERROR_MESSAGE, $message);
        });

        return $failed;
    }

    public function test_a_valid_syrian_mobile_number_passes(): void
    {
        $this->assertFalse($this->fails('0912345678'));
    }

    public function test_wrong_length_fails(): void
    {
        $this->assertTrue($this->fails('091234567')); // 9 digits
        $this->assertTrue($this->fails('09123456789')); // 11 digits
    }

    public function test_not_starting_with_09_fails(): void
    {
        $this->assertTrue($this->fails('0812345678'));
        $this->assertTrue($this->fails('9312345678'));
    }

    public function test_non_digit_characters_fail(): void
    {
        $this->assertTrue($this->fails('+963912345678'));
        $this->assertTrue($this->fails('0912 345678'));
        $this->assertTrue($this->fails('0912-345678'));
        $this->assertTrue($this->fails('09123abc78'));
    }

    public function test_non_string_value_fails(): void
    {
        $this->assertTrue($this->fails(912345678));
        $this->assertTrue($this->fails(null));
    }
}
