<?php

declare(strict_types=1);

namespace Cycle\Tests\Acceptance\Common;

use Cycle\ActiveRecord\ActiveRecord;
use Cycle\ActiveRecord\Facade;
use Cycle\ActiveRecord\Internal\TransactionFacade;
use Cycle\ActiveRecord\Query\ActiveQuery;
use Cycle\ActiveRecord\Repository\ActiveRepository;
use Cycle\Database\DatabaseInterface;
use Cycle\ORM\EntityManagerInterface;
use Cycle\ORM\Exception\RunnerException;
use Cycle\ORM\Heap\HeapInterface;
use Cycle\ORM\ORMInterface;
use Cycle\ORM\SchemaInterface;
use Cycle\ORM\Select;
use Cycle\ORM\Select\Repository;
use Cycle\Testing\Database\Attribute\Isolate;
use Cycle\Testing\Database\Driver;
use Cycle\Testing\Database\Isolation;
use Cycle\Testing\ORM\OrmTestCase;
use Cycle\Tests\Stub\Entity\Identity;
use Cycle\Tests\Stub\Entity\Post;
use Cycle\Tests\Stub\Entity\User;
use Cycle\Tests\Stub\Repository\RepositoryWithActiveQuery;
use Cycle\Transaction\Exception\TransactionException;
use Cycle\Transaction\TransactionMode;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Core\Exception\SkipTest;
use Testo\Expect;
use Testo\Test;

/**
 * ActiveRecord scenarios against the seeded database of the suite, through the {@see Facade} that
 * `testo.php` binds to each test's ORM.
 */
#[Test]
#[Covers(ActiveRecord::class)]
#[Covers(ActiveRepository::class)]
#[Covers(ActiveQuery::class)]
#[Covers(Facade::class)]
#[Covers(TransactionFacade::class)]
final class ActiveRecordTest extends OrmTestCase
{
    // region Finding entities

    public function findsOneEntityByScope(): void
    {
        $user = User::findOne(['id' => 1]);
        Assert::instanceOf($user, User::class);
        Assert::same($user->name, 'Antony');

        $byName = User::findOne(['name' => 'John']);
        Assert::instanceOf($byName, User::class);
        Assert::same($byName->id, 2);
    }

    public function findsAllEntities(): void
    {
        Assert::count(User::findAll(), 2);
    }

    public function findsEntityByPrimaryKey(): void
    {
        $first = User::findByPK(1);
        Assert::instanceOf($first, User::class);
        Assert::same($first->name, 'Antony');

        $second = User::findByPK(2);
        Assert::instanceOf($second, User::class);
        Assert::same($second->name, 'John');
    }

    public function selectsEntityViaQuery(): void
    {
        $user = User::query()->where('id', 1)->fetchOne();

        Assert::instanceOf($user, User::class);
        Assert::same($user->name, 'Antony');
    }

    public function makeCreatesProxyInstance(): void
    {
        $user = User::make(['name' => 'Alex']);

        Assert::instanceOf($user, User::class);
        Assert::notSame($user::class, User::class);
        Assert::same($user->name, 'Alex');
    }

    // endregion

    // region Persisting and deleting

    public function savesEntity(): void
    {
        $user = new User('Alex');

        Assert::true($user->save());
        Assert::count(User::findAll(), 3);

        $stored = $this->selectEntity(User::class, cleanHeap: true)->wherePK($user->id)->fetchOne();
        Assert::same($stored->name, $user->name);
    }

    public function savesEntityWithinTransaction(): void
    {
        ActiveRecord::transact(static function (EntityManagerInterface $em) use (&$user): void {
            $user = new User('Alex');
            Assert::true($user->save());
        });

        Assert::count(User::findAll(), 3);
        $stored = $this->selectEntity(User::class, cleanHeap: true)->wherePK($user->id)->fetchOne();
        Assert::same($stored->name, $user->name);
    }

    public function saveOrFailThrowsOnUniqueViolation(): never
    {
        $this->driver === Driver::SQLite and throw new SkipTest(
            'The failed insert stays in the statement cache of cycle/database and breaks the next user insert '
            . 'on SQLite: https://github.com/cycle/database/issues/131',
        );

        // `name` carries a unique index; persisting a duplicate must surface the driver error.
        Expect::exception(\Throwable::class)->withMessageContaining('SQLSTATE');

        (new User('John'))->saveOrFail();
    }

    public function saveOrFailPersistsEntityOutsideTransaction(): void
    {
        $user = new User('Alex');

        $user->saveOrFail();

        Assert::count(User::findAll(), 3);
        $stored = $this->selectEntity(User::class, cleanHeap: true)->wherePK($user->id)->fetchOne();
        Assert::same($stored->name, $user->name);
    }

    public function deletesEntity(): void
    {
        $user = User::findByPK(1);
        Assert::instanceOf($user, User::class);

        Assert::true($user->delete());
        Assert::count(User::findAll(), 1);
    }

    public function deleteOrFailRemovesEntity(): void
    {
        $user = User::findByPK(1);
        Assert::instanceOf($user, User::class);

        $user->deleteOrFail();
        Assert::count(User::findAll(), 1);
    }

    public function deleteOrFailWithinGroupActions(): void
    {
        $user = User::findByPK(1);
        Assert::instanceOf($user, User::class);

        ActiveRecord::groupActions(static function () use ($user): void {
            $user->deleteOrFail();
        });

        Assert::count(User::findAll(), 1);
    }

    // endregion

    // region Grouped actions and transactions

    public function groupActionsPersistsMultipleEntities(): void
    {
        ActiveRecord::groupActions(static function () use (&$userOne, &$userTwo): void {
            ($userOne = new User('Foo'))->saveOrFail();
            ($userTwo = new User('Bar'))->saveOrFail();
        });

        Assert::count(User::findAll(), 4);

        $storedOne = $this->selectEntity(User::class, cleanHeap: true)->wherePK($userOne->id)->fetchOne();
        Assert::same($storedOne->name, $userOne->name);

        $storedTwo = $this->selectEntity(User::class, cleanHeap: true)->wherePK($userTwo->id)->fetchOne();
        Assert::same($storedTwo->name, $userTwo->name);
    }

    public function groupActionsReturnsValueWithoutActions(): void
    {
        $result = ActiveRecord::groupActions(static fn(): string => 'foo');

        Assert::same($result, 'foo');
    }

    public function groupActionsNestedInCurrentModeRunsInner(): void
    {
        $result = ActiveRecord::groupActions(
            static fn() => ActiveRecord::groupActions(static fn(): bool => true),
            TransactionMode::Current,
        );

        Assert::true($result);
    }

    #[Isolate(Isolation::None)]
    public function groupActionsInCurrentModeWithoutTransactionThrows(): never
    {
        Expect::exception(RunnerException::class);

        ActiveRecord::groupActions(static function (): void {
            User::findByPK(1)->delete();
        }, TransactionMode::Current);
    }

    #[Isolate(Isolation::None)]
    public function groupActionsInStrictModeOutsideTransactionThrows(): never
    {
        Expect::exception(RunnerException::class);

        ActiveRecord::groupActions(static function (): void {
            (new User('Foo'))->saveOrFail();
        }, TransactionMode::Current);
    }

    #[Isolate(Isolation::None)]
    public function groupActionsInExclusiveModeOutsideTransactionSucceeds(): void
    {
        $user = ActiveRecord::groupActions(static function (): User {
            $user = new User('ExclusiveUser');
            $user->save();
            return $user;
        }, TransactionMode::Exclusive);

        try {
            Assert::notNull(User::query()->where('name', 'ExclusiveUser')->fetchOne());
        } finally {
            ActiveRecord::groupActions(static fn(): bool => $user->delete(), TransactionMode::Ignore);
        }

        Assert::same($this->database->getDriver()->getTransactionLevel(), 0);
    }

    #[Isolate(Isolation::None)]
    public function groupActionsInExclusiveModeInsideTransactionThrows(): never
    {
        $this->database->begin();
        try {
            Expect::exception(TransactionException::class)
                ->withMessageContaining('exclusive');

            ActiveRecord::groupActions(static fn(): bool => true, TransactionMode::Exclusive);
        } finally {
            $this->database->rollback();
        }
    }

    #[Isolate(Isolation::None)]
    public function groupActionsInIgnoreModeOutsideTransactionSucceeds(): void
    {
        # Two separate groups: saving and deleting in one group cancel out and run no command at all.
        $user = ActiveRecord::groupActions(static function (): User {
            $user = new User('TestUser');
            $user->save();
            return $user;
        }, TransactionMode::Ignore);
        try {
            Assert::notNull(User::query()->where('name', 'TestUser')->fetchOne());
        } finally {
            ActiveRecord::groupActions(static fn(): bool => $user->delete(), TransactionMode::Ignore);
        }

        Assert::null(User::query()->where('name', 'TestUser')->fetchOne());
    }

    public function deletesMultipleEntitiesInGroupActions(): void
    {
        Assert::count(User::findAll(), 2);

        $userOne = User::findByPK(1);
        $userTwo = User::findByPK(2);

        ActiveRecord::groupActions(static function () use ($userOne, $userTwo): void {
            Assert::true($userOne->delete());
            Assert::true($userTwo->delete());
        });

        Assert::count(User::findAll(), 0);
    }

    public function transactRunsGroupActionsInsideManualTransaction(): void
    {
        ActiveRecord::transact(static function () use (&$userOne, &$userTwo): void {
            ActiveRecord::groupActions(static function () use (&$userOne, &$userTwo): void {
                ($userOne = new User('Foo'))->saveOrFail();
                ($userTwo = new User('Bar'))->saveOrFail();
            }, TransactionMode::Current);
        });

        Assert::count(User::findAll(), 4);

        $storedOne = $this->selectEntity(User::class, cleanHeap: true)->wherePK($userOne->id)->fetchOne();
        Assert::same($storedOne->name, $userOne->name);
    }

    public function transactOnEntityClassRunsGroupActions(): void
    {
        User::transact(static function (DatabaseInterface $dbal) use (&$userOne, &$userTwo): void {
            User::groupActions(static function (EntityManagerInterface $em) use (&$userOne, &$userTwo): void {
                $em->persist($userOne = new User('Foo'));

                ($userTwo = new User('Bar'))->saveOrFail();
            }, TransactionMode::Current);
        });

        Assert::count(User::findAll(), 4);

        $storedOne = $this->selectEntity(User::class, cleanHeap: true)->wherePK($userOne->id)->fetchOne();
        Assert::same($storedOne->name, $userOne->name);

        $storedTwo = $this->selectEntity(User::class, cleanHeap: true)->wherePK($userTwo->id)->fetchOne();
        Assert::same($storedTwo->name, $userTwo->name);
    }

    public function groupActionsRestoresEntityManagerAfterCompletion(): void
    {
        $emBefore = TransactionFacade::getEntityManager();

        ActiveRecord::groupActions(static function (): void {
            (new User('Foo'))->saveOrFail();
        });

        $emAfter = TransactionFacade::getEntityManager();

        Assert::same($emBefore, $emAfter);
    }

    public function groupActionsRestoresEntityManagerAfterException(): void
    {
        $emBefore = TransactionFacade::getEntityManager();

        try {
            ActiveRecord::groupActions(static function (): never {
                throw new \RuntimeException('test error');
            });
        } catch (\RuntimeException) {
            // Expected
        }

        $emAfter = TransactionFacade::getEntityManager();

        Assert::same($emBefore, $emAfter);
    }

    public function nestedGroupActionsRestoreContextProperly(): void
    {
        $emBefore = TransactionFacade::getEntityManager();

        ActiveRecord::groupActions(static function () use ($emBefore): void {
            $emInOuter = TransactionFacade::getEntityManager();
            Assert::notSame($emInOuter, $emBefore);

            ActiveRecord::groupActions(static function () use ($emInOuter): void {
                $emInInner = TransactionFacade::getEntityManager();
                Assert::notSame($emInInner, $emInOuter);
                (new User('Bar'))->saveOrFail();
            }, TransactionMode::Current);

            $emAfterInner = TransactionFacade::getEntityManager();
            Assert::same($emAfterInner, $emInOuter);
        });

        $emAfter = TransactionFacade::getEntityManager();
        Assert::same($emAfter, $emBefore);
    }

    public function transactExecutesOrmActions(): void
    {
        User::transact(function (
            DatabaseInterface $dbal,
            EntityManagerInterface $em,
        ) use (&$user1, &$user2, &$user3, &$user4): void {
            ($user1 = new User('Foo'))->save();
            ($user2 = new User('Bar'))->saveOrFail();
            $em->persist($user3 = new User('Baz'));
            $em->persistState($user4 = new User('Qux'));
        });

        Assert::count(User::findAll(), 6);

        foreach ([$user1, $user2, $user3, $user4] as $created) {
            $stored = $this->selectEntity(User::class, cleanHeap: true)->wherePK($created->id)->fetchOne();
            Assert::same($stored->name, $created->name);
        }
    }

    public function transactExecutesOrmActionsImmediately(): void
    {
        User::transact(static function (DatabaseInterface $dbal, EntityManagerInterface $em): void {
            $before = $dbal->table('user')->count();

            (new User('Zoe'))->save();
            $em->persist(new User('Max'));

            // FlushMode::OnWrite flushes each operation right away, so both rows are already
            // visible within the open transaction (before it is committed).
            Assert::same($dbal->table('user')->count(), $before + 2);
        });

        Assert::count(User::findAll(), 4);
    }

    public function transactResolvesCallbackParameters(): void
    {
        $args = User::transact(static fn(
            SchemaInterface $schema,
            EntityManagerInterface $em,
            ORMInterface $orm,
            HeapInterface $heap,
            DatabaseInterface $dbal,
        ): array => \func_get_args());

        Assert::array($args)->hasCount(5);
    }

    public function transactRestoresEntityManagerAfterException(): void
    {
        $emBefore = TransactionFacade::getEntityManager();

        try {
            User::transact(static function (): never {
                throw new \RuntimeException('test error');
            });
        } catch (\RuntimeException) {
            // Expected
        }

        $emAfter = TransactionFacade::getEntityManager();

        Assert::same($emBefore, $emAfter);
    }

    // endregion

    // region Multiple databases

    public function persistsEntityIntoItsOwnDatabase(): void
    {
        $post = new Post('Hello');

        Assert::true($post->save());
        Assert::int($post->id)->greaterThan(0);

        // The row physically lives in the `secondary` database...
        Assert::same($this->dbal->database('secondary')->table('post')->count(), 1);
        // ...and not in the default one.
        Assert::false($this->database->hasTable('post'));
    }

    public function runsIndependentTransactionsPerDatabase(): void
    {
        User::transact(static fn(EntityManagerInterface $em) => $em->persist(new User('Alice')));
        Post::transact(static fn(EntityManagerInterface $em) => $em->persist(new Post('First')));

        Assert::count(User::findAll(), 3);
        Assert::count(Post::findAll(), 1);
    }

    public function rejectsCrossDatabaseEntityWithinTransaction(): never
    {
        Expect::exception(TransactionException::class);

        // The transaction is opened on the default database (via User), so a Post (secondary
        // database) must be rejected by the Entity Manager guard.
        User::transact(static fn(EntityManagerInterface $em) => $em->persist(new Post('Should not be allowed')));
    }

    public function rollsBackFailedTransactionWithoutTouchingOtherDatabase(): void
    {
        try {
            Post::transact(static function (EntityManagerInterface $em): void {
                $em->persist(new Post('Doomed'));
                throw new \RuntimeException('boom');
            });
            Assert::fail('Expected the callback exception to propagate.');
        } catch (\RuntimeException $e) {
            Assert::same($e->getMessage(), 'boom');
        }

        Assert::count(Post::findAll(), 0);
        Assert::count(User::findAll(), 2);
    }

    public function defaultAndSecondaryUseDistinctDrivers(): void
    {
        $defaultDriver = $this->dbal->database('default')->getDriver(DatabaseInterface::WRITE)->getName();
        $secondaryDriver = $this->dbal->database('secondary')->getDriver(DatabaseInterface::WRITE)->getName();

        Assert::notSame($defaultDriver, $secondaryDriver);
        Assert::same($secondaryDriver, 'secondary');
    }

    // endregion

    // region Repositories and queries

    public function defaultRepositoryIsReturned(): void
    {
        Assert::instanceOf(User::getRepository(), Repository::class);
    }

    public function repositoryFetchesOneEntity(): void
    {
        $user = (new ActiveRepository(User::class))->findOne(['id' => 2]);

        Assert::instanceOf($user, User::class);
        Assert::same($user->id, 2);
    }

    public function repositoryFetchesOneEntityByPrimaryKey(): void
    {
        $user = (new ActiveRepository(User::class))->findByPK(2);

        Assert::instanceOf($user, User::class);
        Assert::same($user->id, 2);
    }

    public function repositoryFetchesAllEntities(): void
    {
        $users = (new ActiveRepository(User::class))->findAll();

        Assert::count($users, 2);
        foreach ($users as $user) {
            Assert::instanceOf($user, User::class);
        }
    }

    public function customRepositoryUsesActiveQuery(): void
    {
        $user = (new RepositoryWithActiveQuery())->withNameStartLetter('J')->findOne();

        Assert::instanceOf($user, User::class);
        Assert::same($user->name[0], 'J');
    }

    public function extendedRepositoryConstructorResolvesEntity(): void
    {
        $repository = new class extends ActiveRepository {
            public function __construct()
            {
                parent::__construct(User::class);
            }
        };

        Assert::instanceOf($repository->findOne(), User::class);
    }

    public function selectMethodIsImmutable(): void
    {
        $repository = new ActiveRepository(User::class);

        Assert::notSame($repository->select(), $repository->select());
    }

    public function forUpdateMethodIsImmutable(): void
    {
        $repository = new ActiveRepository(User::class);

        Assert::notSame($repository->forUpdate(), $repository->forUpdate());
    }

    public function queryReturnsActiveQueryForRole(): void
    {
        Assert::instanceOf(Identity::query(), ActiveQuery::class);
        Assert::same(User::query()->getRole(), User::class);
    }

    public function tableNameIsResolvedFromSchema(): void
    {
        Assert::same(User::tableName(), 'user');
        Assert::same(Identity::tableName(), 'user_identity');
    }

    // endregion

    /**
     * @param bool $cleanHeap Read from the database rather than return the instance from the heap.
     */
    private function selectEntity(string $role, bool $cleanHeap = false): Select
    {
        $cleanHeap and $this->orm->getHeap()->clean();

        return new Select($this->orm, $role);
    }
}
