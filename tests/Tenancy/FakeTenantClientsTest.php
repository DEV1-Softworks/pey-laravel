<?php

declare(strict_types=1);

namespace Dev1\Pey\Laravel\Tests\Tenancy;

use Dev1\Pey\Dto\Request\CreatePushNotificationRequest;
use Dev1\Pey\Dto\Request\CreateQrRequest;
use Dev1\Pey\Dto\Request\RegisterBankAccountRequest;
use Dev1\Pey\Enum\Entity;
use Dev1\Pey\Exception\BankAccountNotAllowedException;
use Dev1\Pey\Exception\NotFoundException;
use Dev1\Pey\Laravel\Tenancy\FakeTenantClients;
use Dev1\Pey\Laravel\Tests\Support\TestSecrets;
use Dev1\Pey\Testing\FakePeyClient;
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

    public function testTwoTenantsNeverShareAnIdSoNeitherReadsTheOthersTransactions(): void
    {
        $fakes = new FakeTenantClients([], self::clock());
        $a = self::transactionsOf($fakes->for('worker-a'));
        $b = self::transactionsOf($fakes->for('worker-b'));

        self::assertNotSame($a['qr'], $b['qr'], 'Each fake numbering from 1 would give both tenants the same first QR.');
        self::assertSame([], array_values(array_intersect($a['transactions'], $b['transactions'])));

        foreach ([['worker-a', $b], ['worker-b', $a]] as [$tenant, $other]) {
            foreach ($other['transactions'] as $id) {
                try {
                    $fakes->for($tenant)->transactions()->get($id);
                    self::fail(\sprintf('%s read another tenant\'s transaction.', $tenant));
                } catch (NotFoundException) {
                }
            }
        }
        foreach ([...$a['transactions'], ...$b['transactions']] as $id) {
            $owner = \in_array($id, $a['transactions'], true) ? 'worker-a' : 'worker-b';
            self::assertSame($id, $fakes->for($owner)->transactions()->get($id)->id);
        }
    }

    /**
     * A paid QR and a pending push notification.
     *
     * @return array{qr: string, transactions: list<string>}
     */
    private static function transactionsOf(FakePeyClient $pey): array
    {
        $qr = $pey->codi()->createQr(new CreateQrRequest('150.00'))->id;
        $payment = $pey->simulateQrPayment($qr)->transaction->id;
        $push = $pey->codi()->createPushNotification(new CreatePushNotificationRequest('99.00', '5512345678'))->transactionId;

        return ['qr' => $qr, 'transactions' => [$payment, $push]];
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
