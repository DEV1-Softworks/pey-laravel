<?php

declare(strict_types=1);

namespace Dev1\Pey\Laravel\Tests\Tenancy;

use Dev1\Pey\Dto\Request\CreateQrRequest;
use Dev1\Pey\Dto\Request\RegisterBankAccountRequest;
use Dev1\Pey\Enum\Entity;
use Dev1\Pey\Exception\BankAccountNotAllowedException;
use Dev1\Pey\Laravel\Tenancy\FakeTenantClients;
use Dev1\Pey\Laravel\Tests\Support\TestSecrets;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

#[CoversClass(FakeTenantClients::class)]
final class FakeTenantClientsTest extends TestCase
{
    public function testEachTenantKeepsOneFakeOfItsOwn(): void
    {
        $fakes = new FakeTenantClients([], self::clock());

        $a = $fakes->for('worker-a');

        self::assertSame($a, $fakes->for('worker-a'));
        self::assertNotSame($a, $fakes->for('worker-b'));
    }

    public function testATenantsFakeSeesOnlyItsOwnCalls(): void
    {
        $fakes = new FakeTenantClients([], self::clock());

        $fakes->for('worker-a')->codi()->createQr(new CreateQrRequest('150.00'));

        self::assertCount(1, $fakes->for('worker-a')->callsTo('codi.createQr'));
        self::assertSame([], $fakes->for('worker-b')->recordedCalls());
    }

    public function testTheFakesUseTheAllowlistAndTheClockTheyAreGiven(): void
    {
        $fakes = new FakeTenantClients([TestSecrets::CLABE], self::clock());

        $fakes->for('worker-a')->bankAccounts()->register(new RegisterBankAccountRequest('Main', 'Pey Laravel Test', TestSecrets::CLABE, Entity::Business));
        $qr = $fakes->for('worker-a')->codi()->createQr(new CreateQrRequest('150.00'));
        $transaction = $fakes->for('worker-a')->simulateQrPayment($qr->id)->transaction;
        self::assertSame('2031-05-04T03:02:01+00:00', $transaction->dateCreated->format(\DATE_ATOM));

        $this->expectException(BankAccountNotAllowedException::class);
        $fakes->for('worker-b')->bankAccounts()->register(new RegisterBankAccountRequest('Main', 'Pey Laravel Test', TestSecrets::OTHER_CLABE, Entity::Business));
    }

    private static function clock(): ClockInterface
    {
        return new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2031-05-04T03:02:01+00:00');
            }
        };
    }
}
