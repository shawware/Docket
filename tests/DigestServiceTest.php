<?php

// Copyright © 2026 shawware.com.au

declare(strict_types=1);

namespace Shawware\Docket\Tests;

use PHPUnit\Framework\TestCase;
use Shawware\Docket\ChannelListService;
use Shawware\Docket\DigestService;
use Shawware\Docket\ListRenderer;
use Shawware\Docket\Storage\InMemoryStorage;
use Shawware\Docket\Tests\Fakes\RecordingSlackApi;

final class DigestServiceTest extends TestCase
{
    public function testDmsEachAssigneeGroupedByChannel(): void
    {
        [$digest, $storage, $slackApi] = $this->makeDigestService();

        $storage->createTask('C1', 'Mine in C1', 'U_ME', 1000, false, null, 'U1');
        $storage->createTask('C2', 'Mine in C2', 'U_ME', 1000, false, null, 'U1');
        $storage->createTask('C1', 'Not mine', 'U_OTHER', 2000, false, null, 'U1');

        $digest->run();

        $this->assertSame(['U_ME', 'U_OTHER'], $this->sortedUnique($slackApi->openedDms));

        $myDigest = $this->postedMessageTextFor($slackApi, 'D123');
        $this->assertStringContainsString('Mine in C1', $myDigest);
        $this->assertStringContainsString('Mine in C2', $myDigest);
        $this->assertStringNotContainsString('Not mine', $myDigest);
    }

    public function testAssigneeDigestLeadsWithHowManyOpenTasksTheyHave(): void
    {
        [$digest, $storage, $slackApi] = $this->makeDigestService();

        $storage->createTask('C1', 'Task A', 'U_ME', 1000, false, null, 'U1');
        $storage->createTask('C1', 'Task B', 'U_ME', 2000, false, null, 'U1');

        $digest->run();

        $this->assertStringContainsString('You have 2 open tasks.', $this->postedMessageTextFor($slackApi, 'D123'));
    }

    public function testAssigneeDigestShowsHowManyOpenTasksAreInProgress(): void
    {
        [$digest, $storage, $slackApi] = $this->makeDigestService();

        $storage->createTask('C1', 'Task A', 'U_ME', 1000, false, null, 'U1');
        $running = $storage->createTask('C1', 'Task B', 'U_ME', 2000, false, null, 'U1');
        $storage->createTask('C1', 'Task C', 'U_ME', 3000, false, null, 'U1');
        $storage->startTask($running['id'], 'U_ME');

        $digest->run();

        $text = $this->postedMessageTextFor($slackApi, 'D123');
        $this->assertStringContainsString('You have 3 open tasks (1 in progress).', $text);
        $this->assertStringContainsString('🔵 Task B', $text);
        $this->assertStringContainsString('⚪ Task A', $text);
    }

    public function testAssigneeDigestShowsPausedTasksSeparatelyFromInProgress(): void
    {
        [$digest, $storage, $slackApi] = $this->makeDigestService();

        $running = $storage->createTask('C1', 'Task A', 'U_ME', 1000, false, null, 'U1');
        $held = $storage->createTask('C1', 'Task B', 'U_ME', 2000, false, null, 'U1');
        $storage->createTask('C1', 'Task C', 'U_ME', 3000, false, null, 'U1');
        $storage->startTask($running['id'], 'U_ME');
        $storage->startTask($held['id'], 'U_ME');
        $storage->pauseTask($held['id']);

        $digest->run();

        $text = $this->postedMessageTextFor($slackApi, 'D123');
        $this->assertStringContainsString('You have 3 open tasks (1 in progress, 1 paused).', $text);
        $this->assertStringContainsString('⏸️ Task B', $text);
    }

    public function testAssigneeDigestOmitsTheInProgressPartWhenOnlyPausedTasksExist(): void
    {
        [$digest, $storage, $slackApi] = $this->makeDigestService();

        $held = $storage->createTask('C1', 'Task B', 'U_ME', 1000, false, null, 'U1');
        $storage->startTask($held['id'], 'U_ME');
        $storage->pauseTask($held['id']);

        $digest->run();

        $this->assertStringContainsString('You have 1 open task (1 paused).', $this->postedMessageTextFor($slackApi, 'D123'));
    }

    public function testAssigneeDigestOmitsTheInProgressCountWhenNothingIsInProgress(): void
    {
        [$digest, $storage, $slackApi] = $this->makeDigestService();

        $storage->createTask('C1', 'Task A', 'U_ME', 1000, false, null, 'U1');

        $digest->run();

        $this->assertStringNotContainsString('in progress', $this->postedMessageTextFor($slackApi, 'D123'));
    }

    public function testInProgressTasksAreNotCountedAsCompletedOrSwept(): void
    {
        [$digest, $storage] = $this->makeDigestService();
        $running = $storage->createTask('C1', 'Running', 'U_ME', 1000, false, null, 'U1');
        $storage->startTask($running['id'], 'U_ME');

        $report = implode("\n", $digest->run());

        $this->assertNotNull($storage->getTask($running['id']));
        $this->assertStringNotContainsString('completed since last check', $report);
    }

    public function testAssigneeDigestUsesSingularWordingForOneOpenTask(): void
    {
        [$digest, $storage, $slackApi] = $this->makeDigestService();

        $storage->createTask('C1', 'Only task', 'U_ME', 1000, false, null, 'U1');

        $digest->run();

        $this->assertStringContainsString('You have 1 open task.', $this->postedMessageTextFor($slackApi, 'D123'));
        $this->assertStringNotContainsString('1 open tasks.', $this->postedMessageTextFor($slackApi, 'D123'));
    }

    public function testAssigneeDigestLeadsWithACompletedCountWhenSomethingWasCompletedSinceLastCheck(): void
    {
        [$digest, $storage, $slackApi] = $this->makeDigestService();

        $storage->createTask('C1', 'Still open', 'U_ME', 1000, false, null, 'U1');
        $done = $storage->createTask('C1', 'Just finished', 'U_ME', 2000, false, null, 'U1');
        $storage->markDone($done['id']);

        $digest->run();

        $text = $this->postedMessageTextFor($slackApi, 'D123');
        // The completed line must come before the open-count line ("It can go first").
        $this->assertMatchesRegularExpression(
            '/You completed 1 task since the last check.*You have 1 open task\./s',
            $text
        );
    }

    public function testAssigneeDigestOmitsTheCompletedLineWhenNothingWasCompleted(): void
    {
        [$digest, $storage, $slackApi] = $this->makeDigestService();

        $storage->createTask('C1', 'Still open', 'U_ME', 1000, false, null, 'U1');

        $digest->run();

        $this->assertStringNotContainsString('completed', $this->postedMessageTextFor($slackApi, 'D123'));
    }

    public function testAssigneeDigestDoesNotCountAnUnassignedDoneTaskAsAnyonesCompletion(): void
    {
        [$digest, $storage, $slackApi] = $this->makeDigestService();

        $storage->createTask('C1', 'Still open', 'U_ME', 1000, false, null, 'U1');
        $done = $storage->createTask('C1', 'Done, never assigned', null, 2000, false, null, 'U1');
        $storage->markDone($done['id']);

        $digest->run();

        $this->assertStringNotContainsString('completed', $this->postedMessageTextFor($slackApi, 'D123'));
    }

    public function testAssigneeWithNoOpenTasksGetsNoDigestDm(): void
    {
        [$digest, $storage, $slackApi] = $this->makeDigestService();

        $done = $storage->createTask('C1', 'Done task', 'U_ME', 1000, false, null, 'U1');
        $storage->markDone($done['id']);

        $digest->run();

        $this->assertNotContains('U_ME', $slackApi->openedDms);
    }

    public function testPostsAnUnassignedSummaryOnlyToChannelsWithUnassignedOpenTasks(): void
    {
        [$digest, $storage, $slackApi] = $this->makeDigestService();

        $storage->createTask('C1', 'Needs an owner', null, 1000, false, null, 'U1');
        $storage->createTask('C2', 'Already assigned', 'U_ME', 1000, false, null, 'U1');

        $digest->run();

        $summaryPosts = array_filter(
            $slackApi->postedMessages,
            static fn(array $m): bool => $m['fallbackText'] === 'Channel task summary'
        );

        $this->assertCount(1, $summaryPosts, 'only one channel has an unassigned open task');
        $summary = reset($summaryPosts);
        $this->assertSame('C1', $summary['channel']);
        $text = json_encode($summary['blocks']);
        $this->assertStringContainsString('Needs an owner', $text);
        $this->assertStringContainsString('Unassigned (1):', $text, 'heading must show the count, not the word "tasks"');
    }

    public function testChannelSummaryLeadsWithTheTotalOpenTaskCountNotJustUnassigned(): void
    {
        [$digest, $storage, $slackApi] = $this->makeDigestService();

        $storage->createTask('C1', 'Needs an owner', null, 1000, false, null, 'U1');
        $storage->createTask('C1', 'Already assigned', 'U_ME', 2000, false, null, 'U1');

        $digest->run();

        $summaryPosts = array_filter(
            $slackApi->postedMessages,
            static fn(array $m): bool => $m['fallbackText'] === 'Channel task summary'
        );
        $summary = reset($summaryPosts);

        // 2 open tasks total in C1, only 1 of them unassigned.
        $this->assertStringContainsString('There are 2 open tasks in this channel.', json_encode($summary['blocks']));
    }

    public function testChannelSummaryUsesSingularWordingForOneOpenTask(): void
    {
        [$digest, $storage, $slackApi] = $this->makeDigestService();

        $storage->createTask('C1', 'Needs an owner', null, 1000, false, null, 'U1');

        $digest->run();

        $summaryPosts = array_filter(
            $slackApi->postedMessages,
            static fn(array $m): bool => $m['fallbackText'] === 'Channel task summary'
        );
        $text = json_encode(reset($summaryPosts)['blocks']);

        $this->assertStringContainsString('There are 1 open task in this channel.', $text);
    }

    public function testChannelSummaryReportsOverdueTasksEvenWhenEveryoneIsAssigned(): void
    {
        [$digest, $storage, $slackApi] = $this->makeDigestService();
        $overdueDate = new \DateTimeImmutable('-2 days');

        // Fully assigned — no unassigned tasks — but one is overdue. Before
        // this change, a fully-assigned channel got no summary post at all.
        $storage->createTask('C1', 'Overdue but assigned', 'U_ME', 1000, false, $overdueDate, 'U1');

        $digest->run();

        $summaryPosts = array_filter(
            $slackApi->postedMessages,
            static fn(array $m): bool => $m['fallbackText'] === 'Channel task summary'
        );

        $this->assertCount(1, $summaryPosts, 'an overdue task must trigger a channel post even with nothing unassigned');
        $text = json_encode(reset($summaryPosts)['blocks'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('⚠️ Overdue (1)', $text);
        $this->assertStringContainsString('Overdue but assigned', $text);
        $this->assertStringNotContainsString('Unassigned', $text, 'nothing is unassigned, so that section must not appear');
    }

    public function testChannelSummaryOmitsTheOverdueSectionWhenNothingIsOverdue(): void
    {
        [$digest, $storage, $slackApi] = $this->makeDigestService();

        $storage->createTask('C1', 'Needs an owner', null, 1000, false, null, 'U1');

        $digest->run();

        $summaryPosts = array_filter(
            $slackApi->postedMessages,
            static fn(array $m): bool => $m['fallbackText'] === 'Channel task summary'
        );
        $text = json_encode(reset($summaryPosts)['blocks']);

        $this->assertStringNotContainsString('Overdue', $text);
    }

    public function testChannelSummaryIsSilentWhenNothingIsUnassignedOrOverdue(): void
    {
        [$digest, $storage, $slackApi] = $this->makeDigestService();
        $futureDate = new \DateTimeImmutable('+30 days');

        $storage->createTask('C1', 'Assigned and not due yet', 'U_ME', 1000, false, $futureDate, 'U1');

        $digest->run();

        $summaryPosts = array_filter(
            $slackApi->postedMessages,
            static fn(array $m): bool => $m['fallbackText'] === 'Channel task summary'
        );

        $this->assertSame([], $summaryPosts);
    }

    public function testChannelSummaryLeadsWithHowManyTasksWereCompleted(): void
    {
        [$digest, $storage, $slackApi] = $this->makeDigestService();

        $storage->createTask('C1', 'Still open', 'U_ME', 1000, false, null, 'U1');
        $done = $storage->createTask('C1', 'Just finished', 'U_ME', 2000, false, null, 'U1');
        $storage->markDone($done['id']);

        $digest->run();

        $text = json_encode($this->channelSummaryBlocksFor($slackApi, 'C1'));
        // "lead with" — the completed line must come before the open-count line.
        $this->assertMatchesRegularExpression(
            '/1 task completed since the last check.*There are 1 open task/s',
            $text
        );
    }

    public function testChannelSummaryUsesSingularWordingForOneCompletedTask(): void
    {
        [$digest, $storage, $slackApi] = $this->makeDigestService();

        $done = $storage->createTask('C1', 'Just finished', 'U_ME', 1000, false, null, 'U1');
        $storage->markDone($done['id']);

        $digest->run();

        $text = json_encode($this->channelSummaryBlocksFor($slackApi, 'C1'));
        $this->assertStringContainsString('1 task completed since the last check', $text);
        $this->assertStringNotContainsString('1 tasks completed', $text);
    }

    public function testChannelSummaryOmitsTheCompletedLineWhenNothingWasCompleted(): void
    {
        [$digest, $storage, $slackApi] = $this->makeDigestService();

        $storage->createTask('C1', 'Needs an owner', null, 1000, false, null, 'U1');

        $digest->run();

        $text = json_encode($this->channelSummaryBlocksFor($slackApi, 'C1'));
        $this->assertStringNotContainsString('completed', $text);
    }

    public function testChannelSummaryStillPostsForACompletionEvenWithZeroOpenTasksLeft(): void
    {
        [$digest, $storage, $slackApi] = $this->makeDigestService();

        $done = $storage->createTask('C1', 'The only task, now done', 'U_ME', 1000, false, null, 'U1');
        $storage->markDone($done['id']);

        // C1 has zero open tasks, so it's absent from channelsWithOpenTasks()
        // — but a completion still needs to be announced.
        $digest->run();

        $text = json_encode($this->channelSummaryBlocksFor($slackApi, 'C1'));
        $this->assertStringContainsString('1 task completed since the last check', $text);
        $this->assertStringContainsString('There are 0 open tasks in this channel.', $text);
    }

    public function testSweepsDoneTasksAndRepublishesEveryChannelWithTasks(): void
    {
        [$digest, $storage, $slackApi] = $this->makeDigestService();

        $open = $storage->createTask('C1', 'Still open', null, 1000, false, null, 'U1');
        $done = $storage->createTask('C1', 'Old done task', null, 2000, false, null, 'U1');
        $storage->markDone($done['id']);

        $digest->run();

        $this->assertNull($storage->getTask($done['id']), 'done task must be swept');
        $this->assertNotNull($storage->getTask($open['id']));

        // publish() posted (no list_state existed yet) rather than updated.
        $this->assertContains('postMessage', $slackApi->calls);
        $this->assertNotNull($storage->getListState('C1'));
    }

    public function testSweepsAndRepublishesAChannelWhoseLastOpenTaskWasJustCompleted(): void
    {
        [$digest, $storage, $slackApi] = $this->makeDigestService();

        $done = $storage->createTask('C1', 'The only task, now done', null, 1000, false, null, 'U1');
        $storage->markDone($done['id']);

        // C1 has zero open tasks, so it's absent from channelsWithOpenTasks()
        // — but it must still be swept and republished (empty list).
        $digest->run();

        $this->assertNull($storage->getTask($done['id']));
        $this->assertNotNull($storage->getListState('C1'), 'a channel with only a just-completed task must still be republished');
    }

    public function testDryRunMakesNoSlackCallsAndMutatesNoStorage(): void
    {
        [$digest, $storage, $slackApi] = $this->makeDigestService();

        $storage->createTask('C1', 'Needs an owner', null, 1000, false, null, 'U1');
        $done = $storage->createTask('C1', 'Assigned, now done', 'U_ME', 2000, false, null, 'U1');
        $storage->markDone($done['id']);

        $digest->run(dryRun: true);

        $this->assertSame([], $slackApi->calls, 'dry run must make no Slack calls at all');
        $this->assertNotNull($storage->getTask($done['id']), 'dry run must not sweep the done task');
        $this->assertNull($storage->getListState('C1'), 'dry run must not publish/save list state');
    }

    public function testDryRunReportDescribesEveryActionThatWouldHappen(): void
    {
        [$digest, $storage] = $this->makeDigestService();

        $storage->createTask('C1', 'Needs an owner', null, 1000, false, null, 'U1');
        $storage->createTask('C1', 'Mine', 'U_ME', 2000, false, null, 'U1');
        $done = $storage->createTask('C1', 'Old done task', null, 3000, false, null, 'U1');
        $storage->markDone($done['id']);

        $report = $digest->run(dryRun: true);
        $text = implode("\n", $report);

        $this->assertStringContainsString('DM U_ME', $text);
        $this->assertStringContainsString('2 open task(s) total, 1 unassigned', $text);
        $this->assertStringContainsString('Sweep C1: 1 done task(s)', $text);
    }

    public function testRealRunAlsoReturnsAReportOfWhatItDid(): void
    {
        [$digest, $storage] = $this->makeDigestService();

        $storage->createTask('C1', 'Mine', 'U_ME', 1000, false, null, 'U1');

        $report = $digest->run();

        $this->assertStringContainsString('DM U_ME', implode("\n", $report));
    }

    /**
     * @return array<int, string>
     */
    private function sortedUnique(array $values): array
    {
        $unique = array_values(array_unique($values));
        sort($unique);

        return $unique;
    }

    private function postedMessageTextFor(RecordingSlackApi $slackApi, string $channel): string
    {
        foreach ($slackApi->postedMessages as $message) {
            if ($message['channel'] === $channel) {
                return json_encode($message['blocks'], JSON_UNESCAPED_UNICODE);
            }
        }

        $this->fail("No message was posted to {$channel}");
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function channelSummaryBlocksFor(RecordingSlackApi $slackApi, string $channel): array
    {
        foreach ($slackApi->postedMessages as $message) {
            if ($message['channel'] === $channel && $message['fallbackText'] === 'Channel task summary') {
                return $message['blocks'];
            }
        }

        $this->fail("No channel summary was posted to {$channel}");
    }

    /**
     * @return array{0: DigestService, 1: InMemoryStorage, 2: RecordingSlackApi}
     */
    private function makeDigestService(): array
    {
        $storage = new InMemoryStorage();
        $slackApi = new RecordingSlackApi();
        $listRenderer = new ListRenderer();
        $channelListService = new ChannelListService($storage, $slackApi, $listRenderer, 3, 90);
        $digestService = new DigestService($storage, $slackApi, $channelListService, $listRenderer);

        return [$digestService, $storage, $slackApi];
    }
}
