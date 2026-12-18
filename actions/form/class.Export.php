<?php

/*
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
 * Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA  02110-1301, USA.
 *
 * Copyright (c) 2008-2010 (original work) Deutsche Institut für Internationale Pädagogische Forschung
 *                         (under the project TAO-TRANSFER);
 *               2009-2012 (update and modification) Public Research Centre Henri Tudor
 *                         (under the project TAO-SUSTAIN & TAO-DEV);
 *
 */
declare(strict_types=1);

/**
 * This container initialize the export form.
 *
 * @access public
 * @author Joel Bout, <joel@taotesting.com>
 * @package tao

 */
class tao_actions_form_Export extends tao_helpers_form_FormContainer
{
    // --- ASSOCIATIONS ---


    // --- ATTRIBUTES ---
    /**
     * @var array
     */
    private $exportHandlers;

    /**
     * @var tao_helpers_form_Form
     */
    private $subForm;

    // --- OPERATIONS ---

    public function __construct($exportHandlers, $subForm, $data)
    {
        $this->exportHandlers = $exportHandlers;
        $this->subForm = $subForm;
        parent::__construct($data);
    }

    public function setInfoBox(string $msg): void
    {
        $infoElement = tao_helpers_form_FormFactory::getElement('infoBox', 'Free');
        $infoElement->setValue($msg);
        $this->form->addElement($infoElement);
    }

    /**
     * Short description of method initForm
     *
     * @access public
     * @author Joel Bout, <joel.bout@tudor.lu>
     * @return mixed
     */
    public function initForm()
    {

        $this->form = new tao_helpers_form_xhtml_Form('exportChooser');

        $this->form->setDecorators([
            'element' => new tao_helpers_form_xhtml_TagWrapper(['tag' => 'div']),
            'group' => new tao_helpers_form_xhtml_TagWrapper(['tag' => 'div', 'cssClass' => 'form-group']),
            'error' => new tao_helpers_form_xhtml_TagWrapper([
                'tag' => 'div',
                'cssClass' => 'form-error ui-state-error ui-corner-all'
            ]),
            'actions-bottom' => new tao_helpers_form_xhtml_TagWrapper(['tag' => 'div', 'cssClass' => 'form-toolbar']),
        ]);

        $exportElt = tao_helpers_form_FormFactory::getElement('export', 'Free');
        $exportElt->setValue(
            '<a href="#" class="form-submitter btn-success small"><span class="icon-export"></span>'
                . __('Export') . '</a>'
        );
        $this->form->setActions([$exportElt], 'bottom');
    }

    /**
     * Short description of method initElements
     *
     * @access public
     * @return mixed
     * @throws common_Exception
     * @author Joel Bout, <joel.bout@tudor.lu>
     */
    public function initElements()
    {
        if (count($this->exportHandlers) > 1) {
            //create the element to select the import format
            $formatElt = tao_helpers_form_FormFactory::getElement('exportHandler', 'Radiobox');
            $formatElt->setDescription(__('Choose export format'));

            //mandatory field
            $formatElt->addValidator(tao_helpers_form_FormFactory::getValidator('NotEmpty'));
            $formatElt->setOptions($this->getFormats());

            if (isset($_POST['exportHandler'])) {
                if (array_key_exists($_POST['exportHandler'], $this->getFormats())) {
                    $formatElt->setValue($_POST['exportHandler']);
                }
            }

            $this->form->addElement($formatElt);
            $this->form->createGroup('formats', '<h3>' . __('Supported export formats') . '</h3>', ['exportHandler']);
        }

        if (isset($this->data['instance'])) {
            $item = $this->data['instance'];
            if ($item instanceof core_kernel_classes_Resource) {
                //add an hidden elt for the instance Uri
                $uriElt = tao_helpers_form_FormFactory::getElement('uri', 'Hidden');
                $uriElt->setValue($item->getUri());
                $this->form->addElement($uriElt);
            }
        }
        if (isset($this->data['class'])) {
            $class = $this->data['class'];
            if ($class instanceof core_kernel_classes_Class) {
                //add an hidden elt for the class uri
                $classUriElt = tao_helpers_form_FormFactory::getElement('classUri', 'Hidden');
                $classUriElt->setValue($class->getUri());
                $this->form->addElement($classUriElt);
            }
        }

        $idElt = tao_helpers_form_FormFactory::getElement('id', 'Hidden');
        $this->form->addElement($idElt);

        $isBulkMode = isset($this->data['export_mode']) && $this->data['export_mode'] === 'bulk';

        if ($isBulkMode) {
            $this->addBulkInstancesElement();
        }

        $hasInstancesElement = false;
        foreach ($this->subForm->getElements() as $element) {
            if ($isBulkMode && $element->getName() === 'instances') {
                $hasInstancesElement = true;
                $this->addSelectionSummaryElement(false);
                continue;
            }
            $this->form->addElement($element);
        }
        foreach ($this->subForm->getGroups() as $group) {
            $elements = $group['elements'];
            if ($isBulkMode && $hasInstancesElement) {
                $elements = array_map(static function ($name) {
                    return $name === 'instances' ? 'exportSelectionSummary' : $name;
                }, $elements);
            }
            $this->form->createGroup($group['title'], $group['title'], $elements, $group['options']);
        }

        if ($isBulkMode && !$hasInstancesElement) {
            $this->addSelectionSummaryElement();
        }
    }

    /**
     * Adds the hidden element carrying the bulk selection, using the same
     * convention as the export form submit: a JSON array of encoded URIs.
     */
    private function addBulkInstancesElement(): void
    {
        $uris = [];
        foreach ($this->data['items'] as $resource) {
            if ($resource instanceof core_kernel_classes_Resource) {
                $uris[] = tao_helpers_Uri::encode($resource->getUri());
            }
        }

        $instancesElt = tao_helpers_form_FormFactory::getElement('bulkInstances', 'Hidden');
        $instancesElt->setValue(rawurlencode(json_encode($uris)));
        $this->form->addElement($instancesElt);

        //keep the display data across format changes, the form re-submits on radio change
        if (isset($this->data['export_selection']) && is_array($this->data['export_selection'])) {
            $selectionElt = tao_helpers_form_FormFactory::getElement('selection', 'Hidden');
            $selectionElt->setValue(rawurlencode(json_encode($this->data['export_selection'])));
            $this->form->addElement($selectionElt);
        }
    }

    /**
     * Adds a read-only selection summary (classes + individual resources)
     * so the exported content is visible without a checkbox list.
     */
    private function addSelectionSummaryElement(bool $createGroup = true): void
    {
        $summaryElt = tao_helpers_form_FormFactory::getElement('exportSelectionSummary', 'Free');
        $summaryElt->setValue($this->buildSelectionSummaryHtml());
        $this->form->addElement($summaryElt);
        if ($createGroup) {
            //an empty title would fall back to the group name, keep it invisible instead
            $this->form->createGroup('exportSelection', ' ', ['exportSelectionSummary']);
        }
    }

    /**
     * @return string HTML reuse of the resource-selection-summary markup, decorated with the export class
     */
    private function buildSelectionSummaryHtml(): string
    {
        $selection = isset($this->data['export_selection']) && is_array($this->data['export_selection'])
            ? $this->data['export_selection']
            : [];
        //the selection comes from client-side JSON, only accept list-shaped
        //values with array entries, anything else falls back to empty lists
        $classes = isset($selection['classes']) && is_array($selection['classes'])
            ? array_values(array_filter($selection['classes'], 'is_array'))
            : [];
        $individuals = isset($selection['instances']) && is_array($selection['instances'])
            ? array_values(array_filter($selection['instances'], 'is_array'))
            : [];
        $total = isset($selection['total']) ? (int)$selection['total'] : count($classes) + count($individuals);

        $html = '<div class="resource-selection-summary export export-selection-summary">';
        $html .= '<header class="selection-summary-overview"><p>' . __('%d resources', $total) . '</p></header>';

        if (count($classes) > 0) {
            $html .= '<div class="list-container selection-summary-classes">';
            $html .= '<div class="container-title"><h6>' . __('Classes (%d)', count($classes)) . '</h6></div>';
            $html .= '<div class="container-content"><div class="resource-list"><ul class="selection-summary-list">';
            foreach ($classes as $class) {
                $html .= $this->buildSelectionSummaryRow(
                    'folder',
                    (string)($class['label'] ?? ''),
                    (string)($class['classLabel'] ?? '')
                );
            }
            $html .= '</ul></div></div></div>';
        }

        if (count($individuals) > 0) {
            $html .= '<div class="list-container selection-summary-individual">';
            $html .= '<div class="container-title"><h6>'
                . __('Individual resources (%d)', count($individuals)) . '</h6></div>';
            $html .= '<div class="container-content"><div class="resource-list"><ul class="selection-summary-list">';
            foreach ($individuals as $individual) {
                $html .= $this->buildSelectionSummaryRow(
                    'item',
                    (string)($individual['label'] ?? ''),
                    (string)($individual['classLabel'] ?? '')
                );
            }
            $html .= '</ul></div></div></div>';
        }

        $html .= '</div>';

        return $html;
    }

    /**
     * @param string $icon
     * @param string $label
     * @param string $classLabel
     * @return string
     */
    private function buildSelectionSummaryRow(string $icon, string $label, string $classLabel = ''): string
    {
        $escapedLabel = htmlspecialchars($label, ENT_QUOTES);

        $row = '<li><a href="#" title="' . $escapedLabel . '">';
        $row .= '<span class="icon-' . $icon . '"></span>';
        $row .= '<span class="selection-summary-item-text">';
        $row .= '<span class="selection-summary-item-label">' . $escapedLabel . '</span>';
        if ($classLabel !== '') {
            $row .= '<span class="selection-summary-item-class">'
                . htmlspecialchars($classLabel, ENT_QUOTES) . '</span>';
        }
        $row .= '</span></a></li>';

        return $row;
    }

    private function getFormats()
    {
        $returnValue = [];
        foreach ($this->exportHandlers as $exportHandler) {
            $returnValue[get_class($exportHandler)] = $exportHandler->getLabel();
        }
        return $returnValue;
    }
}
