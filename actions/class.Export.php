<?php

/**
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; under version 2
 * of the License (non-upgradable).
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, write to the Free Software
 * Foundation, Inc., 31 Milk St # 960789 Boston, MA 02196 USA.
 *
 * Copyright (c) 2002-2008 (original work) Public Research Centre Henri Tudor & University of Luxembourg
 *                         (under the
 * project TAO & TAO2);
 *   2008-2010 (update and modification) Deutsche Institut für Internationale Pädagogische Forschung
 *                         (under the project TAO-TRANSFER);
 *   2009-2012 (update and modification) Public Research Centre Henri Tudor
 *                         (under the project TAO-SUSTAIN & TAO-DEV);
 *   2013-2026 (update and modification) Open Assessment Technologies SA;
 */

declare(strict_types=1);

use oat\generis\model\OntologyAwareTrait;
use oat\tao\model\export\Form\BulkExportFormModifier;
use oat\oatbox\log\LoggerAwareTrait;
use oat\tao\model\resources\SecureResourceServiceInterface;
use oat\tao\model\task\ExportByHandler;
use oat\tao\model\taskQueue\QueueDispatcher;
use oat\tao\model\taskQueue\TaskLogActionTrait;

/**
 * This controller provide the actions to export and manage exported data
 */
class tao_actions_Export extends tao_actions_CommonModule
{
    use TaskLogActionTrait;
    use OntologyAwareTrait;
    use LoggerAwareTrait;

    /**
     * @return mixed
     * @throws common_Exception
     */
    public function index()
    {
        $formData = [];

        if ($this->hasRequestParameter('classUri') && trim($this->getRequestParameter('classUri')) !== '') {
            $formData['class'] = $this->getClass(tao_helpers_Uri::decode($this->getRequestParameter('classUri')));
        }

        if (
            $this->hasRequestParameter('uri')
            && $this->hasRequestParameter('classUri')
            && trim($this->getRequestParameter('uri')) !== ''
        ) {
            $formData['instance'] = $this->getResource(tao_helpers_Uri::decode($this->getRequestParameter('uri')));
        }

        $bulkInstances = [];
        $bulkParameter = $this->hasRequestParameter('bulkInstances') ? 'bulkInstances' : 'instances';
        if (
            $this->hasRequestParameter($bulkParameter)
            && trim((string)$this->getRequestParameter($bulkParameter)) !== ''
        ) {
            $bulkInstances = $this->getBulkInstances($bulkParameter);
        }

        if (!empty($bulkInstances)) {
            $formData['items'] = $bulkInstances;
            $formData['export_mode'] = 'bulk';
            $formData['instance'] = $formData['instance'] ?? $bulkInstances[0];

            if ($this->hasRequestParameter('selection')) {
                $selection = json_decode(urldecode((string)$this->getRequestParameter('selection')), true);
                if (is_array($selection)) {
                    $formData['export_selection'] = $selection;
                }
            }
        }

        $formData['id'] = $this->getRequestParameter('id');

        if (!$this->isExportable($formData)) {
            $this->setData('message', $this->getNotExportableMessage($formData));
            $this->setView('form/export_error_feedback.tpl', 'tao');

            return;
        }

        $handlers = $this->getAvailableExportHandlers();
        $exporter = $this->getCurrentExporter();
        if ($exporter === null) {
            throw new common_exception_BadRequest('Exporter is not found');
        }

        $selectedResource = $formData['instance'] ?? $formData['class'];

        if (!$selectedResource) {
            throw new common_exception_MissingParameter();
        }

        $formFactory = $this->getFormFactory($handlers, $exporter, $selectedResource, $formData);
        $exportForm = $formFactory->getForm();
        $exportForm->setValues(['exportHandler' => get_class($exporter)]);
        $this->setData('exportForm', $exportForm->render());

        // if export form submitted
        if ($this->hasRequestParameter('exportChooser_sent') && $this->getRequestParameter('exportChooser_sent') == 1) {
            $exportData = $this->getRequestParameters();

            if (isset($exportData['instances'])) {
                $instances = json_decode(urldecode($exportData['instances']));
                unset($exportData['instances']);

                //allow to export complete classes
                if (isset($exportData['type']) && $exportData['type'] === 'class') {
                    $children = [[]];
                    foreach ($instances as $instance) {
                        $class = $this->getClass(tao_helpers_Uri::decode($instance));
                        $children[] = $class->getInstances();
                    }
                    $exportData['instances'] = array_merge(...$children);
                } else {
                    foreach ($instances as $instance) {
                        $exportData['instances'][] = tao_helpers_Uri::decode($instance);
                    }
                }

                if (!empty($exportData['instances'])) {
                    $this->getSecureResourceService()->validatePermissions($exportData['instances'], ['READ']);
                }
            } elseif (isset($exportData['exportInstance'])) {
                $exportData['exportInstance'] = tao_helpers_Uri::decode($exportData['exportInstance']);

                $this->getSecureResourceService()->validatePermissions([$exportData['exportInstance']], ['READ']);
            }

            /** @var QueueDispatcher $queueDispatcher */
            $queueDispatcher = $this->getServiceLocator()->get(QueueDispatcher::SERVICE_ID);

            $task = $queueDispatcher->createTask(
                new ExportByHandler(),
                [
                    ExportByHandler::PARAM_EXPORT_HANDLER => get_class($exporter),
                    ExportByHandler::PARAM_EXPORT_DATA    => $exportData
                ],
                __('Export "%s" in %s', $selectedResource->getLabel(), $exporter->getLabel())
            );

            return $this->returnTaskJson($task);
        }

        $context = Context::getInstance();
        $this->setData('export_extension', $context->getExtensionName());
        $this->setData('export_module', $context->getModuleName());
        $this->setData('export_action', $context->getActionName());

        $this->setData('formTitle', __('Export'));
        $this->setView('form/export.tpl', 'tao');
    }

    protected function getFormFactory(
        array $handlers,
        tao_models_classes_export_ExportHandler $exporter,
        core_kernel_classes_Resource $selectedResource,
        array $formData
    ): tao_actions_form_Export {
        $options = [];
        if (($formData['export_mode'] ?? null) === 'bulk') {
            $options[tao_helpers_form_FormContainer::FORM_MODIFIERS] = [BulkExportFormModifier::class];
            $options[BulkExportFormModifier::OPTION_CONTEXT] = [
                'resources' => $formData['items'],
                'selection' => $formData['export_selection'] ?? null,
            ];
        }

        return new tao_actions_form_Export($handlers, $exporter->getExportForm($selectedResource), $formData, $options);
    }

    /**
     * Is the metadata of the given resource is exportable?
     *
     * @param array $formData
     *
     * @return bool
     * @author Gyula Szucs, <gyula@taotesting.com>
     */
    protected function isExportable(array $formData): bool
    {
        return true;
    }

    /**
     * Return a message, if the metadata of the resource is not exportable
     *
     * @return string
     * @author Gyula Szucs, <gyula@taotesting.com>
     */
    protected function getNotExportableMessage($formData): string
    {
        return __('Metadata export is not available for the selected resource.');
    }

    protected function getResourcesToExport()
    {
        $returnValue = [];
        if ($this->hasRequestParameter('uri') && trim($this->getRequestParameter('uri')) != '') {
            $returnValue[] = $this->getResource(tao_helpers_Uri::decode($this->getRequestParameter('uri')));
        } elseif ($this->hasRequestParameter('classUri') && trim($this->getRequestParameter('classUri')) != '') {
            $class = $this->getClass(tao_helpers_Uri::decode($this->getRequestParameter('classUri')));
            $resourceService = $this->getSecureResourceService();
            $returnValue = $resourceService->getAllChildren($class);
        } else {
            $this->logWarning('No resources to export');
        }

        return $returnValue;
    }

    private function getSecureResourceService(): SecureResourceServiceInterface
    {
        return $this->getServiceLocator()->get(SecureResourceServiceInterface::SERVICE_ID);
    }

    /**
     * Returns the resources selected in bulk mode, from the `instances`
     * request parameter (JSON array of encoded URIs, same convention as the
     * export form submit).
     *
     * An empty decoded array yields an empty result instead of an error: the
     * legacy export form submits `instances=%5B%5D` when it has neither the
     * bulk hidden input nor `instances_*` checkboxes, and such a submission
     * must keep going through the legacy filename/resource export path.
     *
     * @return core_kernel_classes_Resource[]
     * @throws common_exception_MissingParameter
     */
    private function getBulkInstances(string $parameter): array
    {
        $rawInstances = (string)$this->getRequestParameter($parameter);
        $decoded = json_decode(urldecode($rawInstances));

        if (!is_array($decoded)) {
            throw new common_exception_MissingParameter('instances');
        }

        $uris = [];
        foreach ($decoded as $encodedUri) {
            $uri = tao_helpers_Uri::decode((string)$encodedUri);
            if ($uri !== '' && !in_array($uri, $uris, true)) {
                $uris[] = $uri;
            }
        }

        if (empty($uris)) {
            return [];
        }

        $this->getSecureResourceService()->validatePermissions($uris, ['READ']);

        $resources = [];
        foreach ($uris as $uri) {
            $resources[] = $this->getResource($uri);
        }

        return $resources;
    }

    /**
     * Returns the selected ExportHandler
     *
     * @return tao_models_classes_export_ExportHandler
     * @throws common_Exception
     */
    private function getCurrentExporter()
    {
        if ($this->hasRequestParameter('exportHandler')) {
            $exportHandler = $_REQUEST['exportHandler'];//allow method "GET"
            if (
                class_exists($exportHandler)
                && in_array('tao_models_classes_export_ExportHandler', class_implements($exportHandler))
            ) {
                return new $exportHandler();
            } else {
                throw new common_Exception('Unknown or incompatible ExporterHandler: \'' . $exportHandler . '\'');
            }
        } else {
            return current($this->getAvailableExportHandlers());
        }
    }

    /**
     * Override this function to add your own custom ExportHandlers
     *
     * @return \tao_models_classes_export_ExportHandler[]
     */
    protected function getAvailableExportHandlers()
    {
        return [
            new tao_models_classes_export_RdfExporter()
        ];
    }
}
