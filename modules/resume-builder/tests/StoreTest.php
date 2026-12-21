<?php

declare(strict_types=1);

namespace Platform\ResumeBuilder\Tests;

use Platform\ResumeBuilder\Resume;
use Platform\ResumeBuilder\Store;

final class StoreTest extends TestCase
{
    public function testSaveAndLoadAgainstAnAccount(): void
    {
        $userId = $this->user();
        [$id, $errors] = $this->store->save($userId, $this->completeResume());

        self::assertSame([], $errors);
        // A resume kept only in the browser is lost when the browser is cleared, and a
        // candidate who comes back to find it gone does not come back again.
        $loaded = $this->store->load($userId, (int)$id);
        self::assertNotNull($loaded);
        self::assertSame('Priya Nair', $loaded->name());
    }

    public function testAnotherAccountsResumeIsNotReachableByGuessingTheId(): void
    {
        $mine = $this->user('mine@example.com');
        $theirs = $this->user('theirs@example.com');
        [$id] = $this->store->save($mine, $this->completeResume());

        self::assertNull($this->store->load($theirs, (int)$id));
        self::assertFalse($this->store->delete($theirs, (int)$id));
        // Still there.
        self::assertNotNull($this->store->load($mine, (int)$id));
    }

    public function testSavingOverAnotherAccountsResumeIsRefused(): void
    {
        $mine = $this->user('mine@example.com');
        $theirs = $this->user('theirs@example.com');
        [$id] = $this->store->save($mine, $this->completeResume());

        // The id arrives from the browser; without the ownership check a candidate could
        // overwrite somebody else's resume by changing a number in a form.
        [$saved, $errors] = $this->store->save($theirs, Resume::fromArray(['contact' => ['name' => 'Intruder']]), (int)$id);
        self::assertNull($saved);
        self::assertArrayHasKey('id', $errors);
        self::assertSame('Priya Nair', $this->store->load($mine, (int)$id)->name());
    }

    public function testUpdatingReplacesRatherThanAddingARow(): void
    {
        $userId = $this->user();
        [$id] = $this->store->save($userId, $this->completeResume());

        $data = $this->completeResume()->data;
        $data['contact']['name'] = 'Priya R Nair';
        [$sameId] = $this->store->save($userId, Resume::fromArray($data), (int)$id);

        self::assertSame((int)$id, (int)$sameId);
        self::assertCount(1, $this->store->listFor($userId));
        self::assertSame('Priya R Nair', $this->store->load($userId, (int)$id)->name());
    }

    public function testTheScoreIsStoredAlongsideSoAListCanShowItWithoutRescoring(): void
    {
        $userId = $this->user();
        [$id] = $this->store->save($userId, $this->completeResume());
        self::assertSame(100, (int)$this->store->listFor($userId)[0]['score']);
    }

    public function testTheListDoesNotCarryTheResumeContents(): void
    {
        $userId = $this->user();
        $this->store->save($userId, $this->completeResume());

        // Loading ten full resumes to render a list of ten links is work nobody asked for.
        $row = $this->store->listFor($userId)[0];
        self::assertArrayNotHasKey('data', $row);
        self::assertArrayHasKey('title', $row);
        self::assertArrayHasKey('updated_at', $row);
    }

    public function testATitleIsDerivedWhenNoneIsGiven(): void
    {
        $userId = $this->user();
        [$id] = $this->store->save($userId, $this->completeResume());
        self::assertSame('Priya Nair — Research Associate', $this->store->listFor($userId)[0]['title']);
    }

    public function testAnOversizedResumeIsRefusedRatherThanTruncated(): void
    {
        $userId = $this->user();
        // Every section filled to its own cap. One section alone cannot reach the byte
        // limit; together they can, which is why MAX_BYTES is set below what the
        // per-section caps allow — a limit that cannot be reached is not a limit.
        $huge = Resume::fromArray([
            'contact'      => ['name' => 'Priya'],
            'summary'      => str_repeat('summary ', 300),
            'experience'   => array_map(
                static fn(int $i): array => [
                    'title' => "Role {$i}", 'employer' => "Employer {$i}",
                    'bullets' => array_map(
                        static fn(int $j): string => "Line {$i}-{$j} " . str_repeat('detail ', 70),
                        range(1, 12)
                    ),
                ],
                range(1, 20)
            ),
            'projects'     => array_map(
                static fn(int $i): array => [
                    'name' => "Project {$i}", 'description' => str_repeat('described ', 110),
                    'techniques' => array_map(static fn(int $j): string => "Technique {$i}-{$j}", range(1, 20)),
                ],
                range(1, 15)
            ),
            'publications' => array_map(
                static fn(int $i): string => "Publication {$i} " . str_repeat('citation ', 40),
                range(1, 40)
            ),
        ]);

        // Truncating would save something that silently differs from what the candidate
        // wrote, which is worse than refusing.
        self::assertGreaterThan(Store::MAX_BYTES, strlen($huge->toJson()));
        [$id, $errors] = $this->store->save($userId, $huge);
        self::assertNull($id);
        self::assertArrayHasKey('data', $errors);
        self::assertSame(0, $this->store->count($userId));
    }

    public function testAnAccountCannotKeepUnlimitedResumes(): void
    {
        $userId = $this->user();
        for ($i = 0; $i < Store::MAX_PER_ACCOUNT; $i++) {
            [$id] = $this->store->save($userId, $this->completeResume());
            self::assertNotNull($id);
        }

        // Without the cap, one account can fill the database and take the site down for
        // everybody — which matters on shared hosting.
        [$overflow, $errors] = $this->store->save($userId, $this->completeResume());
        self::assertNull($overflow);
        self::assertArrayHasKey('id', $errors);
    }

    public function testTheCapAppliesToNewResumesNotUpdates(): void
    {
        $userId = $this->user();
        $ids = [];
        for ($i = 0; $i < Store::MAX_PER_ACCOUNT; $i++) {
            [$id] = $this->store->save($userId, $this->completeResume());
            $ids[] = (int)$id;
        }
        // Somebody at the limit must still be able to edit what they have.
        [$saved, $errors] = $this->store->save($userId, $this->completeResume(), $ids[0]);
        self::assertSame($ids[0], (int)$saved);
        self::assertSame([], $errors);
    }

    public function testDeleteFreesASlot(): void
    {
        $userId = $this->user();
        [$id] = $this->store->save($userId, $this->completeResume());
        self::assertTrue($this->store->delete($userId, (int)$id));
        self::assertSame(0, $this->store->count($userId));
        self::assertNull($this->store->load($userId, (int)$id));
    }

    public function testTrainingIsNotSuggestedForSkillsAlreadyListed(): void
    {
        foreach ([['ELISA', 'Advanced immunoassay design'], ['qpcr', 'qPCR for beginners'], ['lc-ms', 'LC-MS fundamentals']] as [$key, $title]) {
            $this->db->insert('rb_suggested_training', [
                'skill_key' => $key, 'title' => $title, 'provider' => 'An institute', 'active' => 1,
            ]);
        }

        // Somebody should not be told to learn what they have just said they know.
        $suggested = $this->store->suggestedTraining($this->completeResume());
        $titles = array_column($suggested, 'title');
        self::assertNotContains('Advanced immunoassay design', $titles);
        self::assertContains('qPCR for beginners', $titles);
    }

    public function testTrainingMatchingIgnoresCase(): void
    {
        $this->db->insert('rb_suggested_training', [
            'skill_key' => 'elisa', 'title' => 'ELISA basics', 'active' => 1,
        ]);
        self::assertCount(0, $this->store->suggestedTraining($this->completeResume()));
    }

    public function testInactiveTrainingIsNotSuggested(): void
    {
        $this->db->insert('rb_suggested_training', [
            'skill_key' => 'qpcr', 'title' => 'Retired course', 'active' => 0,
        ]);
        self::assertCount(0, $this->store->suggestedTraining($this->completeResume()));
    }
}
