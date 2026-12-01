<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Command\ContactScheduledExportCommand;
use Mautic\LeadBundle\Entity\ContactExportScheduler;
use Mautic\LeadBundle\Entity\ContactExportSchedulerRepository;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\LeadModel;
use Symfony\Component\HttpFoundation\Request;

final class ContactBackgroundExportFunctionalTest extends MauticMysqlTestCase
{
    private string $exportDir;

    protected function setUp(): void
    {
        $this->exportDir = sys_get_temp_dir().'/mautic_contact_exports_'.getmypid();

        $this->configParams['contact_export_in_background'] = true;
        $this->configParams['contact_export_dir']           = $this->exportDir;

        parent::setUp();
    }

    protected function beforeTearDown(): void
    {
        array_map(unlink(...), glob($this->exportDir.'/*') ?: []);
        if (is_dir($this->exportDir)) {
            rmdir($this->exportDir);
        }
    }

    public function testAFailedExportIsLoggedAndKeptForRetryWithoutBlockingOtherExports(): void
    {
        $this->createContacts();
        $broken = $this->requestBackgroundExport();
        $broken->setData(['orderBy' => 'l.no_such_column'] + $broken->getData());
        $this->em->flush();
        $this->requestBackgroundExport();

        $command = $this->testSymfonyCommand(ContactScheduledExportCommand::COMMAND_NAME);

        $this->assertSame(1, $command->getStatusCode());
        $this->assertStringContainsString('Contact export email(s) sent: 1', $command->getDisplay());
        $this->assertStringContainsString('Contact export(s) failed: 1', $command->getDisplay());
        $this->em->clear();
        $remaining = $this->getSchedulerRepository()->findAll();
        $this->assertCount(1, $remaining);
        $this->assertSame($broken->getId(), $remaining[0]->getId());
    }

    public function testAnExportWithoutContactsContainsOnlyTheHeaderOfAnExportWithContacts(): void
    {
        $this->createContacts();
        $this->requestBackgroundExport();
        $this->testSymfonyCommand(ContactScheduledExportCommand::COMMAND_NAME);
        $withContacts = $this->readOnlyExport();
        $this->assertCount(3, $withContacts);

        array_map(unlink(...), glob($this->exportDir.'/*') ?: []);
        $this->requestBackgroundExport(['ids' => json_encode([PHP_INT_MAX])]);
        $this->testSymfonyCommand(ContactScheduledExportCommand::COMMAND_NAME);

        $this->assertSame([$withContacts[0]], $this->readOnlyExport());
    }

    /**
     * @param array<string, string> $parameters
     */
    private function requestBackgroundExport(array $parameters = []): ContactExportScheduler
    {
        $this->client->request(Request::METHOD_POST, '/s/contacts/batchExport', ['filetype' => 'csv'] + $parameters);
        $this->assertResponseIsSuccessful();

        $scheduler = $this->getSchedulerRepository()->findOneBy([], ['id' => 'DESC']);
        $this->assertInstanceOf(ContactExportScheduler::class, $scheduler);

        return $scheduler;
    }

    private function getSchedulerRepository(): ContactExportSchedulerRepository
    {
        return self::getContainer()->get(ContactExportSchedulerRepository::class);
    }

    /**
     * @return array<int, array<int, string|null>>
     */
    private function readOnlyExport(): array
    {
        $files = glob($this->exportDir.'/contacts_export_*.zip') ?: [];
        $this->assertCount(1, $files);

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($files[0]));
        $csv = (string) $zip->getFromName('contacts_export.csv');
        $zip->close();

        return array_map(str_getcsv(...), explode("\n", trim($csv)));
    }

    private function createContacts(): void
    {
        $contacts = [];
        for ($i = 1; $i <= 2; ++$i) {
            $contact = new Lead();
            $contact->setFirstname('First'.$i)->setLastname('Last'.$i)->setEmail('contact'.$i.'@example.com');
            $contacts[] = $contact;
        }

        self::getContainer()->get(LeadModel::class)->saveEntities($contacts);
    }
}
