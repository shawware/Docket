<?php

// Copyright © 2026 shawware.com.au

declare(strict_types=1);

namespace Shawware\Docket\Tests\Storage;

use PHPUnit\Framework\TestCase;
use Shawware\Docket\Storage\StorageInterface;

/**
 * Shared behaviour every StorageInterface implementation must satisfy.
 *
 * Run against InMemoryStorage (InMemoryStorageTest) and MySqlStorage
 * (MySqlStorageTest), proving both backends behave identically rather
 * than duplicating these assertions per backend.
 */
abstract class StorageContractTestCase extends TestCase
{
    abstract protected function createStorage(): StorageInterface;

    public function testGetTaskIsNullForAnUnknownId(): void
    {
        $storage = $this->createStorage();

        $this->assertNull($storage->getTask(999999));
    }

    public function testCreateTaskThenGetTaskRoundTrips(): void
    {
        $storage = $this->createStorage();
        $dueDate = new \DateTimeImmutable('2026-10-01');

        $created = $storage->createTask(
            'C1',
            'Fix the login bug',
            'U_ASSIGNEE',
            1000,
            true,
            $dueDate,
            'U_CREATOR',
            'https://example.slack.com/archives/C1/p123'
        );

        $this->assertSame('C1', $created['channelId']);
        $this->assertSame('Fix the login bug', $created['title']);
        $this->assertSame('U_ASSIGNEE', $created['assigneeUserId']);
        $this->assertTrue($created['important']);
        $this->assertSame(1000, $created['priority']);
        $this->assertEquals($dueDate, $created['dueDate']);
        $this->assertSame('not_started', $created['status']);
        $this->assertNull($created['startedAt']);
        $this->assertSame('U_CREATOR', $created['createdBy']);
        $this->assertSame('https://example.slack.com/archives/C1/p123', $created['sourcePermalink']);
        $this->assertNull($created['completedAt']);

        $fetched = $storage->getTask($created['id']);

        $this->assertEquals($created, $fetched);
    }

    public function testCreateTaskDefaultsAreNullable(): void
    {
        $storage = $this->createStorage();

        $created = $storage->createTask('C1', 'Untitled work', null, 1000, false, null, 'U_CREATOR');

        $this->assertNull($created['assigneeUserId']);
        $this->assertNull($created['dueDate']);
        $this->assertNull($created['sourcePermalink']);
        $this->assertFalse($created['important']);
    }

    public function testTasksForChannelOrdersOpenTasksByPriorityAscending(): void
    {
        $storage = $this->createStorage();

        $storage->createTask('C1', 'Third', null, 3000, false, null, 'U1');
        $storage->createTask('C1', 'First', null, 1000, false, null, 'U1');
        $storage->createTask('C1', 'Second', null, 2000, false, null, 'U1');
        // A different channel — must never appear.
        $storage->createTask('C2', 'Other channel', null, 1000, false, null, 'U1');

        $titles = array_map(
            static fn(array $task): string => $task['title'],
            $storage->tasksForChannel('C1')
        );

        $this->assertSame(['First', 'Second', 'Third'], $titles);
    }

    public function testTasksForChannelCanExcludeDoneTasks(): void
    {
        $storage = $this->createStorage();

        $open = $storage->createTask('C1', 'Open task', null, 1000, false, null, 'U1');
        $done = $storage->createTask('C1', 'Done task', null, 2000, false, null, 'U1');
        $storage->markDone($done['id']);

        $withDone = $storage->tasksForChannel('C1', includeDone: true);
        $withoutDone = $storage->tasksForChannel('C1', includeDone: false);

        $this->assertCount(2, $withDone);
        $this->assertCount(1, $withoutDone);
        $this->assertSame($open['id'], $withoutDone[0]['id']);
    }

    public function testTasksForAssigneeSpansChannels(): void
    {
        $storage = $this->createStorage();

        $storage->createTask('C1', 'Mine in C1', 'U_ME', 1000, false, null, 'U1');
        $storage->createTask('C2', 'Mine in C2', 'U_ME', 1000, false, null, 'U1');
        $storage->createTask('C1', 'Not mine', 'U_OTHER', 1000, false, null, 'U1');

        $titles = array_map(
            static fn(array $task): string => $task['title'],
            $storage->tasksForAssignee('U_ME')
        );

        sort($titles);
        $this->assertSame(['Mine in C1', 'Mine in C2'], $titles);
    }

    public function testUpdateTaskDetailsChangesFieldsButNeverPriority(): void
    {
        $storage = $this->createStorage();
        $created = $storage->createTask('C1', 'Original title', null, 1000, false, null, 'U1');
        $newDueDate = new \DateTimeImmutable('2026-12-25');

        $storage->updateTaskDetails(
            $created['id'],
            'New title',
            'U_NEW_ASSIGNEE',
            $newDueDate,
            true,
            'https://slack.example/archives/C1/p123'
        );

        $updated = $storage->getTask($created['id']);

        $this->assertSame('New title', $updated['title']);
        $this->assertSame('U_NEW_ASSIGNEE', $updated['assigneeUserId']);
        $this->assertEquals($newDueDate, $updated['dueDate']);
        $this->assertTrue($updated['important']);
        $this->assertSame('https://slack.example/archives/C1/p123', $updated['sourcePermalink']);
        $this->assertSame(1000, $updated['priority'], 'editing must never change priority');
    }

    public function testUpdateTaskDetailsCanClearAnExistingSourcePermalink(): void
    {
        $storage = $this->createStorage();
        $created = $storage->createTask(
            'C1',
            'Task',
            null,
            1000,
            false,
            null,
            'U1',
            'https://slack.example/archives/C1/p123'
        );

        $storage->updateTaskDetails($created['id'], 'Task', null, null, false, null);

        $this->assertNull($storage->getTask($created['id'])['sourcePermalink']);
    }

    public function testUpdateTaskDetailsIsANoOpForAnUnknownTaskId(): void
    {
        $storage = $this->createStorage();

        $storage->updateTaskDetails(999999, 'New title', null, null, false, null);

        $this->assertNull($storage->getTask(999999));
    }

    public function testSwapPriorityExchangesRankWithTheAdjacentRowOnly(): void
    {
        $storage = $this->createStorage();

        $first = $storage->createTask('C1', 'First', null, 1000, false, null, 'U1');
        $second = $storage->createTask('C1', 'Second', null, 2000, false, null, 'U1');
        $third = $storage->createTask('C1', 'Third', null, 3000, false, null, 'U1');

        $storage->swapPriority($second['id'], 'up');

        $ordered = array_map(
            static fn(array $task): string => $task['title'],
            $storage->tasksForChannel('C1')
        );

        $this->assertSame(['Second', 'First', 'Third'], $ordered);

        // The row that wasn't involved in the swap must be untouched.
        $this->assertSame(3000, $storage->getTask($third['id'])['priority']);
    }

    public function testSwapPriorityIsANoOpAtListBoundaries(): void
    {
        $storage = $this->createStorage();

        $first = $storage->createTask('C1', 'First', null, 1000, false, null, 'U1');
        $second = $storage->createTask('C1', 'Second', null, 2000, false, null, 'U1');

        $storage->swapPriority($first['id'], 'up');
        $storage->swapPriority($second['id'], 'down');

        $ordered = array_map(
            static fn(array $task): string => $task['title'],
            $storage->tasksForChannel('C1')
        );

        $this->assertSame(['First', 'Second'], $ordered);
    }

    public function testSwapPriorityIsANoOpForAnUnknownTaskId(): void
    {
        $storage = $this->createStorage();

        $storage->swapPriority(999999, 'up');

        $this->assertNull($storage->getTask(999999));
    }

    public function testMarkDoneSetsStatusAndCompletedAtButKeepsTheRow(): void
    {
        $storage = $this->createStorage();
        $created = $storage->createTask('C1', 'Task', null, 1000, false, null, 'U1');

        $storage->markDone($created['id']);

        $updated = $storage->getTask($created['id']);

        $this->assertSame('done', $updated['status']);
        $this->assertNotNull($updated['completedAt']);
        $this->assertCount(1, $storage->tasksForChannel('C1'), 'the row must still be present until swept');
    }

    public function testReopenTaskSetsStatusBackToNotStartedAndClearsCompletedAtWithoutTouchingPriority(): void
    {
        $storage = $this->createStorage();
        $created = $storage->createTask('C1', 'Task', null, 1000, false, null, 'U1');
        $storage->markDone($created['id']);

        $storage->reopenTask($created['id']);

        $updated = $storage->getTask($created['id']);

        $this->assertSame('not_started', $updated['status']);
        $this->assertNull($updated['completedAt']);
        $this->assertNull($updated['startedAt']);
        $this->assertSame(1000, $updated['priority']);
    }

    public function testReopenTaskAfterCompletingAnInProgressTaskClearsStartedAt(): void
    {
        $storage = $this->createStorage();
        $created = $storage->createTask('C1', 'Task', 'U_OWNER', 1000, false, null, 'U1');
        $storage->startTask($created['id'], 'U_OWNER');
        $storage->markDone($created['id']);

        $storage->reopenTask($created['id']);

        $updated = $storage->getTask($created['id']);

        $this->assertSame('not_started', $updated['status']);
        $this->assertNull($updated['startedAt']);
    }

    public function testStartTaskSetsInProgressAndStartedAtWithoutTouchingPriority(): void
    {
        $storage = $this->createStorage();
        $created = $storage->createTask('C1', 'Task', 'U_OWNER', 1000, false, null, 'U1');

        $storage->startTask($created['id'], 'U_CLICKER');

        $updated = $storage->getTask($created['id']);

        $this->assertSame('in_progress', $updated['status']);
        $this->assertNotNull($updated['startedAt']);
        $this->assertSame(1000, $updated['priority']);
        $this->assertSame('U_OWNER', $updated['assigneeUserId'], 'an existing assignee must be kept');
    }

    public function testStartTaskAssignsAnUnassignedTaskToWhoeverStartedIt(): void
    {
        $storage = $this->createStorage();
        $created = $storage->createTask('C1', 'Task', null, 1000, false, null, 'U1');

        $storage->startTask($created['id'], 'U_CLICKER');

        $this->assertSame('U_CLICKER', $storage->getTask($created['id'])['assigneeUserId']);
    }

    public function testStartTaskIsANoOpUnlessTheTaskIsNotStarted(): void
    {
        $storage = $this->createStorage();
        $done = $storage->createTask('C1', 'Done', null, 1000, false, null, 'U1');
        $storage->markDone($done['id']);
        $running = $storage->createTask('C1', 'Running', null, 2000, false, null, 'U1');
        $storage->startTask($running['id'], 'U_FIRST');
        $startedAt = $storage->getTask($running['id'])['startedAt'];

        $storage->startTask($done['id'], 'U_CLICKER');
        $storage->startTask($running['id'], 'U_SECOND');
        $storage->startTask(999999, 'U_CLICKER');

        $this->assertSame('done', $storage->getTask($done['id'])['status']);
        $this->assertNull($storage->getTask($done['id'])['assigneeUserId']);
        $this->assertSame('U_FIRST', $storage->getTask($running['id'])['assigneeUserId']);
        $this->assertEquals($startedAt, $storage->getTask($running['id'])['startedAt']);
    }

    public function testPauseTaskMovesToPausedKeepingStartedAtAndTheAssignee(): void
    {
        $storage = $this->createStorage();
        $created = $storage->createTask('C1', 'Task', null, 1000, false, null, 'U1');
        $storage->startTask($created['id'], 'U_CLICKER');
        $startedAt = $storage->getTask($created['id'])['startedAt'];

        $storage->pauseTask($created['id']);

        $updated = $storage->getTask($created['id']);

        $this->assertSame('paused', $updated['status']);
        $this->assertEquals($startedAt, $updated['startedAt'], 'when work first began is kept');
        $this->assertSame('U_CLICKER', $updated['assigneeUserId']);
        $this->assertSame(1000, $updated['priority']);
    }

    public function testStartTaskResumesAPausedTaskKeepingTheOriginalStartedAtAndAssignee(): void
    {
        $storage = $this->createStorage();
        $created = $storage->createTask('C1', 'Task', null, 1000, false, null, 'U1');
        $storage->startTask($created['id'], 'U_FIRST');
        $startedAt = $storage->getTask($created['id'])['startedAt'];
        $storage->pauseTask($created['id']);

        $storage->startTask($created['id'], 'U_SECOND');

        $updated = $storage->getTask($created['id']);

        $this->assertSame('in_progress', $updated['status']);
        $this->assertEquals($startedAt, $updated['startedAt']);
        $this->assertSame('U_FIRST', $updated['assigneeUserId']);
        $this->assertSame(1000, $updated['priority']);
    }

    public function testPausedTasksCountAsOpenEverywhere(): void
    {
        $storage = $this->createStorage();
        $task = $storage->createTask('C1', 'Paused', 'U_ME', 1000, false, null, 'U1');
        $storage->startTask($task['id'], 'U_ME');
        $storage->pauseTask($task['id']);

        $this->assertCount(1, $storage->tasksForChannel('C1', includeDone: false));
        $this->assertContains($task['id'], array_column($storage->tasksForAssignee('U_ME'), 'id'));
        $this->assertContains('C1', $storage->channelsWithOpenTasks());
        $this->assertContains('U_ME', $storage->assigneesWithOpenTasks());
    }

    public function testMarkDoneAndReopenWorkFromPaused(): void
    {
        $storage = $this->createStorage();
        $task = $storage->createTask('C1', 'Paused', 'U_ME', 1000, false, null, 'U1');
        $storage->startTask($task['id'], 'U_ME');
        $storage->pauseTask($task['id']);

        $storage->markDone($task['id']);
        $this->assertSame('done', $storage->getTask($task['id'])['status']);

        $storage->reopenTask($task['id']);
        $reopened = $storage->getTask($task['id']);
        $this->assertSame('not_started', $reopened['status']);
        $this->assertNull($reopened['startedAt']);
    }

    public function testSweepDoneTasksLeavesPausedRowsAlone(): void
    {
        $storage = $this->createStorage();
        $task = $storage->createTask('C1', 'Paused', 'U_ME', 1000, false, null, 'U1');
        $storage->startTask($task['id'], 'U_ME');
        $storage->pauseTask($task['id']);

        $storage->sweepDoneTasks('C1');

        $this->assertNotNull($storage->getTask($task['id']));
    }

    public function testPauseTaskIsANoOpUnlessTheTaskIsInProgress(): void
    {
        $storage = $this->createStorage();
        $done = $storage->createTask('C1', 'Done', null, 1000, false, null, 'U1');
        $storage->markDone($done['id']);

        $waiting = $storage->createTask('C1', 'Waiting', null, 2000, false, null, 'U1');

        $storage->pauseTask($done['id']);
        $storage->pauseTask($waiting['id']);
        $storage->pauseTask(999999);

        $this->assertSame('done', $storage->getTask($done['id'])['status']);
        $this->assertSame('not_started', $storage->getTask($waiting['id'])['status']);
    }

    public function testInProgressTasksCountAsOpenEverywhere(): void
    {
        $storage = $this->createStorage();
        $task = $storage->createTask('C1', 'Running', 'U_ME', 1000, false, null, 'U1');
        $unassigned = $storage->createTask('C2', 'Running, unassigned', null, 1000, false, null, 'U1');
        $storage->startTask($task['id'], 'U_ME');
        $storage->startTask($unassigned['id'], 'U_ME');
        $storage->pauseTask($unassigned['id']);
        $storage->createTask('C2', 'Waiting', null, 2000, false, null, 'U1');

        $this->assertCount(1, $storage->tasksForChannel('C1', includeDone: false));
        $this->assertContains($task['id'], array_column($storage->tasksForAssignee('U_ME'), 'id'));
        $this->assertContains('C1', $storage->channelsWithOpenTasks());
        $this->assertContains('U_ME', $storage->assigneesWithOpenTasks());
    }

    public function testInProgressUnassignedStateCannotExistBecauseStartingAssigns(): void
    {
        $storage = $this->createStorage();
        $task = $storage->createTask('C1', 'Task', null, 1000, false, null, 'U1');
        $storage->startTask($task['id'], 'U_CLICKER');

        $this->assertSame([], $storage->unassignedTasksForChannel('C1'));
    }

    public function testSwapPriorityTreatsInProgressNeighboursLikeAnyOtherOpenRow(): void
    {
        $storage = $this->createStorage();
        $first = $storage->createTask('C1', 'First', null, 1000, false, null, 'U1');
        $second = $storage->createTask('C1', 'Second', null, 2000, false, null, 'U1');
        $storage->startTask($first['id'], 'U1');

        $storage->swapPriority($second['id'], 'up');

        $this->assertSame(1000, $storage->getTask($second['id'])['priority']);
        $this->assertSame(2000, $storage->getTask($first['id'])['priority']);
    }

    public function testSweepDoneTasksLeavesInProgressRowsAlone(): void
    {
        $storage = $this->createStorage();
        $running = $storage->createTask('C1', 'Running', null, 1000, false, null, 'U1');
        $storage->startTask($running['id'], 'U1');
        $done = $storage->createTask('C1', 'Done', null, 2000, false, null, 'U1');
        $storage->markDone($done['id']);

        $storage->sweepDoneTasks('C1');

        $this->assertNotNull($storage->getTask($running['id']));
        $this->assertNull($storage->getTask($done['id']));
    }

    public function testChannelsWithOpenTasksListsOnlyChannelsWithAnOpenTask(): void
    {
        $storage = $this->createStorage();

        $storage->createTask('C1', 'Open', null, 1000, false, null, 'U1');
        $done = $storage->createTask('C2', 'Will be done', null, 1000, false, null, 'U1');
        $storage->markDone($done['id']);

        $channels = $storage->channelsWithOpenTasks();

        $this->assertContains('C1', $channels);
        $this->assertNotContains('C2', $channels);
    }

    public function testChannelsWithTasksIncludesChannelsWithOnlyDoneTasks(): void
    {
        $storage = $this->createStorage();

        $done = $storage->createTask('C1', 'Will be done', null, 1000, false, null, 'U1');
        $storage->markDone($done['id']);

        $this->assertContains('C1', $storage->channelsWithTasks());
    }

    public function testChannelsWithTasksListsEachChannelOnce(): void
    {
        $storage = $this->createStorage();

        $storage->createTask('C1', 'First', null, 1000, false, null, 'U1');
        $storage->createTask('C1', 'Second', null, 2000, false, null, 'U1');

        $channels = array_filter($storage->channelsWithTasks(), static fn(string $id): bool => $id === 'C1');
        $this->assertCount(1, $channels);
    }

    public function testAssigneesWithOpenTasksListsOnlyUsersWithAnOpenTask(): void
    {
        $storage = $this->createStorage();

        $storage->createTask('C1', 'Open, assigned', 'U_OPEN', 1000, false, null, 'U1');
        $storage->createTask('C1', 'Open, unassigned', null, 2000, false, null, 'U1');
        $done = $storage->createTask('C2', 'Will be done', 'U_DONE', 1000, false, null, 'U1');
        $storage->markDone($done['id']);

        $assignees = $storage->assigneesWithOpenTasks();

        $this->assertContains('U_OPEN', $assignees);
        $this->assertNotContains('U_DONE', $assignees);
        $this->assertNotContains(null, $assignees, 'unassigned tasks must not surface a null entry');
    }

    public function testAssigneesWithOpenTasksListsEachUserOnceEvenAcrossChannels(): void
    {
        $storage = $this->createStorage();

        $storage->createTask('C1', 'In C1', 'U_ME', 1000, false, null, 'U1');
        $storage->createTask('C2', 'In C2', 'U_ME', 1000, false, null, 'U1');

        $assignees = $storage->assigneesWithOpenTasks();

        $this->assertSame(1, count(array_filter($assignees, static fn(string $id): bool => $id === 'U_ME')));
    }

    public function testUnassignedTasksForChannelExcludesAssignedRows(): void
    {
        $storage = $this->createStorage();

        $storage->createTask('C1', 'Unassigned', null, 1000, false, null, 'U1');
        $storage->createTask('C1', 'Assigned', 'U_SOMEONE', 2000, false, null, 'U1');

        $titles = array_map(
            static fn(array $task): string => $task['title'],
            $storage->unassignedTasksForChannel('C1')
        );

        $this->assertSame(['Unassigned'], $titles);
    }

    public function testSweepDoneTasksOnlyRemovesDoneRowsForThatChannel(): void
    {
        $storage = $this->createStorage();

        $done = $storage->createTask('C1', 'Done here', null, 1000, false, null, 'U1');
        $storage->markDone($done['id']);
        $openHere = $storage->createTask('C1', 'Still open here', null, 2000, false, null, 'U1');
        $doneElsewhere = $storage->createTask('C2', 'Done elsewhere', null, 1000, false, null, 'U1');
        $storage->markDone($doneElsewhere['id']);

        $storage->sweepDoneTasks('C1');

        $this->assertNull($storage->getTask($done['id']));
        $this->assertNotNull($storage->getTask($openHere['id']));
        $this->assertNotNull($storage->getTask($doneElsewhere['id']), 'sweep must be scoped to the given channel');
    }

    public function testListStateIsNullUntilSaved(): void
    {
        $storage = $this->createStorage();

        $this->assertNull($storage->getListState('C1'));
    }

    public function testSaveListStateThenGetListStateRoundTrips(): void
    {
        $storage = $this->createStorage();

        $storage->saveListState('C1', '1700000000.123456');

        $this->assertSame(
            ['channelId' => 'C1', 'messageTs' => '1700000000.123456'],
            $storage->getListState('C1')
        );
    }

    public function testSaveListStateUpsertsRatherThanDuplicating(): void
    {
        $storage = $this->createStorage();

        $storage->saveListState('C1', '1700000000.111111');
        $storage->saveListState('C1', '1700000000.222222');

        $this->assertSame(
            ['channelId' => 'C1', 'messageTs' => '1700000000.222222'],
            $storage->getListState('C1')
        );
    }
}
