<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWebapi\Model;

use Magento\Framework\Encryption\EncryptorInterface;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\ResourceModel\WorkflowExecution;

/**
 * An API method may also send mail or call another system. Keep its claim
 * outside this transaction even if local database changes roll back.
 */
class MutationJournal
{
    private const TABLE = 'mageos_workflow_api_result';

    public function __construct(
        private readonly WorkflowExecution $resource,
        private readonly EncryptorInterface $encryptor
    ) {
    }

    /**
     * @param string $key
     * @param callable(): ActionResultInterface $call
     * @throws \Throwable
     */
    public function record(string $key, callable $call): ActionResultInterface
    {
        $this->resource->beginTransaction();
        try {
            $result = $call();
            $this->resource->getConnection()->insert($this->resource->getTable(self::TABLE), [
                'dedupe_key' => sha1($key),
                'output' => $this->encryptor->encrypt(json_encode(
                    $result->getOutput(),
                    JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION
                )),
            ]);
            $this->resource->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->resource->rollBack();
            throw $e;
        }
    }

    public function recover(string $key): ActionResultInterface
    {
        $db = $this->resource->getConnection();
        $output = $db->fetchOne(
            $db->select()->from($this->resource->getTable(self::TABLE), 'output')->where('dedupe_key = ?', sha1($key))
        );
        if (!$output) {
            return ActionResult::failure((string)__(
                'The previous API call has no recorded result. Check what happened before running it again.'
            ));
        }
        return ActionResult::success(json_decode($this->encryptor->decrypt($output), true, 512, JSON_THROW_ON_ERROR));
    }
}
