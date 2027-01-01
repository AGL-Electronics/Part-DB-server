<?php

declare(strict_types=1);

namespace App\Services\Staging;

use App\Entity\Attachments\Attachment;
use App\Entity\Parts\Part;
use App\Entity\Purchasing\PurchaseOrderLine;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final readonly class CatalogueLookupService
{
    public function __construct(
        private EntityManagerInterface $em,
        private AuthorizationCheckerInterface $auth,
        private UrlGeneratorInterface $urls,
    ) {
    }

    public function part(int $id): array
    {
        $part = $this->partEntity($id);
        $link = $this->urls->generate('app_part_show', ['id' => $id]);
        $parameters = [];
        foreach ($part->getParameters() as $parameter) {
            if ($this->auth->isGranted('read', $parameter)) {
                $parameters[] = [
                    'name' => $parameter->getName(),
                    'group' => $parameter->getGroup(),
                    'value' => $parameter->getValueText() !== '' ? $parameter->getValueText() : (string) $parameter->getValueTypical(),
                    'unit' => $parameter->getUnit(),
                ];
            }
        }
        $attachments = [];
        if ($this->auth->isGranted('@attachments.list_attachments')) {
            foreach ($part->getAttachments() as $attachment) {
                if ($this->auth->isGranted('read', $attachment)
                    && (!$attachment->isSecure() || $this->auth->isGranted('show_private', $attachment))) {
                    $attachments[] = $this->attachmentMeta($attachment, $link);
                }
            }
        }

        return [
            'external_id' => (string) $id,
            'display_number' => $part->getIpn() ?? '',
            'name' => $part->getName(),
            'description' => $part->getDescription(),
            'status' => $part->getManufacturingStatus()->value ?? '',
            'classification' => $part->getCategory()?->getFullPath() ?? '',
            'unit' => StagingService::unitOf($part),
            'canonical_link' => $link,
            'source' => 'parts-db',
            'parameters' => $parameters,
            'attachments' => $attachments,
        ];
    }

    public function bulk(mixed $ids): array
    {
        if (!is_array($ids) || !array_is_list($ids) || count($ids) > 50) {
            throw new StagingException('invalid_request');
        }
        $items = [];
        foreach (array_map(StagingInput::id(...), $ids) as $id) {
            try {
                $items[] = $this->part($id);
            } catch (StagingException $e) {
                if ($e->errorCode !== 'not_found') {
                    throw $e;
                }
                $items[] = ['external_id' => (string) $id, 'stale' => true];
            }
        }

        return ['items' => $items];
    }

    public function purchases(int $id): array
    {
        $part = $this->partEntity($id);
        $lines = $this->em->getRepository(PurchaseOrderLine::class)->findBy(['part' => $part], ['id' => 'ASC']);
        $items = [];
        foreach ($lines as $line) {
            $order = $line->getPurchaseOrder();
            if ($order !== null) {
                $items[] = [
                    'order_id' => (string) $order->getId(),
                    'order_number' => $order->getNumber(),
                    'quantity_ordered' => $line->getQuantity(),
                    'quantity_received' => $line->getQuantityReceived(),
                    'fulfillment' => $order->getFulfillment(),
                ];
            }
        }

        return ['items' => $items];
    }

    private function partEntity(int $id): Part
    {
        $part = $this->em->find(Part::class, $id);
        if (!$part instanceof Part || !$this->auth->isGranted('read', $part)) {
            throw new StagingException('not_found');
        }

        return $part;
    }

    private function attachmentMeta(Attachment $attachment, string $link): array
    {
        $path = parse_url($attachment->getExternalPath() ?? '', PHP_URL_PATH);
        $extension = strtolower($attachment->getExtension() ?? pathinfo((string) $path, PATHINFO_EXTENSION));
        $preview = $attachment->is3DModel();
        $externalModel = !$attachment->hasInternal() && in_array($extension, Attachment::MODEL_EXTS, true);

        return [
            'id' => (string) $attachment->getID(),
            'name' => $attachment->getName(),
            'filename' => $attachment->getFilename() ?? '',
            'extension' => $extension,
            'local_file' => $attachment->hasInternal(),
            'preview_3d' => $preview,
            'preview_state' => $preview ? 'previewable' : ($externalModel ? 'needs_local_file' : 'not_3d'),
            'canonical_url' => $link,
        ];
    }
}
