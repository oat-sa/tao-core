<?php

/**
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; under version 2
 * of the License (non-upgradable).
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, write to the Free Software
 * Foundation, Inc., 31 Milk St # 960789 Boston, MA 02196 USA.
 *
 * Copyright (c) 2026 (original work) Open Assessment Technologies SA;
 */

declare(strict_types=1);

namespace oat\tao\model\task;

use ArrayObject;

/**
 * Typed parameters for one bulk resource deletion task.
 */
class BulkDeleteResourcesParams extends ArrayObject
{
    public const PARAM_RESOURCE_IDS = 'resourceIds';
    public const PARAM_RESOURCE_PAYLOADS = 'resourcePayloads';
    public const PARAM_ROOT_CLASS_URI = 'rootClassUri';

    /**
     * Create task parameters from queue payload data.
     *
     * @param array<string,mixed> $params
     */
    public static function fromArray(array $params): self
    {
        return new self($params);
    }

    /**
     * Get resource IDs in this batch.
     *
     * @return string[]
     */
    public function getResourceIds(): array
    {
        return $this[self::PARAM_RESOURCE_IDS] ?? [];
    }

    /**
     * Get signed resource payloads in this batch.
     *
     * @return array<int,array{id:string,signature:string}>
     */
    public function getResourcePayloads(): array
    {
        return $this[self::PARAM_RESOURCE_PAYLOADS] ?? [];
    }

    /**
     * Get the root class URI.
     */
    public function getRootClassUri(): string
    {
        return $this[self::PARAM_ROOT_CLASS_URI] ?? '';
    }
}
