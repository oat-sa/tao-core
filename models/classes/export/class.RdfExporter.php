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
 * Copyright (c) 2013 (original work) Open Assessment Technologies SA (under the project TAO-PRODUCT);
 *
 *
 */

declare(strict_types=1);

use oat\oatbox\event\EventManager;
use oat\oatbox\service\ServiceManager;
use oat\tao\model\event\RdfExportEvent;
use oat\oatbox\Configurable;

/**
 * The tao default rdf export
 *
 * @access  public
 * @author  Joel Bout, <joel@taotesting.com>
 * @package tao
 */
class tao_models_classes_export_RdfExporter extends Configurable implements tao_models_classes_export_ExportHandler
{
    /**
     * @return EventManager
     */
    protected function getEventManager()
    {
        return ServiceManager::getServiceManager()->get(EventManager::SERVICE_ID);
    }

    /**
     * @inheritdoc
     */
    public function getLabel()
    {
        return __('RDF');
    }

    /**
     * @inheritdoc
     */
    public function getExportForm(core_kernel_classes_Resource $resource)
    {
        if ($resource instanceof core_kernel_classes_Class) {
            $formData = ['class' => $resource];
        } else {
            $formData = ['instance' => $resource];
        }

        return (new tao_models_classes_export_RdfExportForm($formData))
            ->getForm();
    }

    /**
     * Run the export process.
     *
     * @param array $formValues
     * @param string $destination
     * @return string
     * @throws \EasyRdf\Exception
     * @throws common_exception_Error
     * @throws Exception
     */
    public function export($formValues, $destination)
    {
        $rdf = '';
        $resources = [];

        if (isset($formValues['filename'], $formValues['instances']) && is_array($formValues['instances'])) {
            foreach ($formValues['instances'] as $uri) {
                $resources[] = new core_kernel_classes_Resource((string)$uri);
            }

            $rdf = $this->getRdfString($resources);
        } elseif (isset($formValues['filename'], $formValues['resource'])) {
            $resources[] = new core_kernel_classes_Class($formValues['resource']);
            $adapter = new tao_helpers_data_GenerisAdapterRdf();
            $rdf = $adapter->export($resources[0]);
        }

        if (empty($rdf) || empty($resources)) {
            return '';
        }

        $name = $formValues['filename'] . '_' . time() . '.rdf';
        $path = tao_helpers_File::concat([$destination, $name]);

        if (!tao_helpers_File::securityCheck($path, true)) {
            throw new Exception('Unauthorized file name');
        }

        if (file_put_contents($path, $rdf)) {
            foreach ($resources as $resource) {
                $this->getEventManager()->trigger(new RdfExportEvent($resource));
            }

            return $path;
        }

        return '';
    }

    /**
     * Exports an array of instances into an rdf string.
     *
     * @param array $instances
     * @return string
     */
    public function getRdfString($instances)
    {
        $rdf = '';
        $xmls = [];
        foreach ($instances as $instance) {
            $xmls[] = $this->getResourceDescriptionXML($instance->getUri());
        }

        if (count($xmls) === 1) {
            $rdf = $xmls[0];
        } elseif (count($xmls) > 1) {
            $baseDom = new DomDocument();
            $baseDom->formatOutput = true;
            $baseDom->loadXML($xmls[0]);

            for ($i = 1, $iMax = count($xmls); $i < $iMax; $i++) {
                $xmlDoc = new SimpleXMLElement($xmls[$i]);
                foreach ($xmlDoc->getNamespaces() as $nsName => $nsUri) {
                    if (!$baseDom->documentElement->hasAttribute('xmlns:' . $nsName)) {
                        $baseDom->documentElement->setAttribute('xmlns:' . $nsName, $nsUri);
                    }
                }
                $newDom = new DOMDocument();
                $newDom->loadXML($xmls[$i]);
                $descriptions = $newDom->getElementsByTagNameNS(
                    'http://www.w3.org/1999/02/22-rdf-syntax-ns#',
                    'Description'
                );

                foreach ($descriptions as $desc) {
                    $newNode = $baseDom->importNode($desc, true);
                    $baseDom->documentElement->appendChild($newNode);
                }
            }

            $rdf = $baseDom->saveXML();
        }

        return $rdf;
    }

    /**
     * Serializes a single resource description, promoting https:// object
     * references to rdf:resource attributes.
     *
     * The core ApiModelOO serializer only recognizes http:// references as
     * rdf:resource attributes; https:// ones would otherwise be emitted as
     * literal CDATA text. The generated description is post-processed here so
     * both schemes serialize the same way, without patching the core
     * serializer itself.
     *
     * @param string $uri
     * @return string
     */
    private function getResourceDescriptionXML($uri)
    {
        $xml = core_kernel_impl_ApiModelOO::singleton()->getResourceDescriptionXML($uri);
        if ($xml === '' || strpos($xml, 'https://') === false) {
            return $xml;
        }

        $dom = new DOMDocument();
        if (!$dom->loadXML($xml)) {
            return $xml;
        }

        foreach ($dom->getElementsByTagName('*') as $node) {
            if ($node->hasAttribute('rdf:resource') || $node->childNodes->length === 0) {
                continue;
            }

            $text = '';
            foreach ($node->childNodes as $child) {
                if ($child->nodeType !== XML_TEXT_NODE && $child->nodeType !== XML_CDATA_SECTION_NODE) {
                    //mixed content is not a plain object reference
                    continue 2;
                }
                $text .= $child->textContent;
            }

            //same reference shape the core serializer accepts for http://
            if (preg_match('/^https?:\/\/(.*)#[a-zA-Z1-9]*/', $text)) {
                $node->setAttribute('rdf:resource', $text);
                while ($node->firstChild !== null) {
                    $node->removeChild($node->firstChild);
                }
            }
        }

        return $dom->saveXML();
    }
}
