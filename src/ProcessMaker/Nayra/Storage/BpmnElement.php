<?php

namespace ProcessMaker\Nayra\Storage;

use DOMAttr;
use DOMElement;
use ProcessMaker\Nayra\Contracts\Bpmn\CallableElementInterface;
use ProcessMaker\Nayra\Contracts\Bpmn\EntityInterface;
use ProcessMaker\Nayra\Contracts\Bpmn\FlowElementInterface;
use ProcessMaker\Nayra\Contracts\Bpmn\FlowElementsContainerInterface;
use ProcessMaker\Nayra\Contracts\Bpmn\FlowNodeInterface;
use ProcessMaker\Nayra\Contracts\Bpmn\ProcessInterface;
use ProcessMaker\Nayra\Contracts\Storage\BpmnElementInterface;
use ProcessMaker\Nayra\Exceptions\ElementNotImplementedException;
use ProcessMaker\Nayra\Exceptions\NamespaceNotImplementedException;

/**
 * Description of BpmnFileElement
 *
 * @property BpmnDocument $ownerDocument
 */
class BpmnElement extends DOMElement implements BpmnElementInterface
{
    /**
     * Get instance of the BPMN element.
     *
     * @param object $owner
     *
     * @return \ProcessMaker\Nayra\Contracts\Bpmn\EntityInterface
     */
    public function getBpmnElementInstance($owner = null)
    {
        $id = $this->getAttribute('id');
        if ($id && $this->ownerDocument->hasBpmnInstance($id)) {
            return $this->ownerDocument->getElementInstanceById($id);
        }

        $mapping = $this->resolveElementMapping();
        if ($mapping === null) {
            return null;
        }

        list($classInterface, $mapProperties) = $mapping;

        return $this->instantiateFromMapping($classInterface, $mapProperties, $owner, $id);
    }

    /**
     * Resolve the BPMN element mapping for this node.
     *
     * @return array|null Null when the element should be skipped.
     *
     * @throws NamespaceNotImplementedException
     * @throws ElementNotImplementedException
     */
    private function resolveElementMapping()
    {
        $map = $this->ownerDocument->getBpmnElementsMapping();
        if (!array_key_exists($this->namespaceURI, $map)) {
            throw new NamespaceNotImplementedException($this->namespaceURI);
        }

        $namespaceMap = $map[$this->namespaceURI];
        if (!array_key_exists($this->localName, $namespaceMap)) {
            if ($this->ownerDocument->getSkipElementsNotImplemented()) {
                return null;
            }
            throw new ElementNotImplementedException($this->localName);
        }

        if ($namespaceMap[$this->localName] === BpmnDocument::SKIP_ELEMENT) {
            return null;
        }

        return $namespaceMap[$this->localName];
    }

    /**
     * Create a BPMN value/instance from a mapping entry.
     *
     * @param mixed $classInterface
     * @param array $mapProperties
     * @param object|null $owner
     * @param string $id
     *
     * @return mixed
     */
    private function instantiateFromMapping($classInterface, array $mapProperties, $owner, $id)
    {
        if ($classInterface === BpmnDocument::IS_REFERENCE
            || $classInterface === BpmnDocument::IS_REFERENCE_OPTIONAL) {
            return $this->ownerDocument->getElementInstanceById(
                $this->nodeValue,
                $classInterface === BpmnDocument::IS_REFERENCE_OPTIONAL
            );
        }

        if ($classInterface === BpmnDocument::TEXT_PROPERTY) {
            $owner->setProperty($this->nodeName, $this->nodeValue);

            return $this->nodeValue;
        }

        if ($classInterface === BpmnDocument::IS_ARRAY) {
            return $this->attributesToArray();
        }

        return $this->createEntityInstance($classInterface, $mapProperties, $id);
    }

    /**
     * Build an associative array from this element's attributes.
     *
     * @return array
     */
    private function attributesToArray()
    {
        $bpmnElement = [];
        foreach ($this->attributes as $attribute) {
            $bpmnElement[$attribute->nodeName] = $attribute->nodeValue;
        }

        return $bpmnElement;
    }

    /**
     * Create and hydrate a BPMN entity instance.
     *
     * @param string $classInterface
     * @param array $mapProperties
     * @param string $id
     *
     * @return EntityInterface
     */
    private function createEntityInstance($classInterface, array $mapProperties, $id)
    {
        $bpmnElement = $this->ownerDocument->getFactory()->create($classInterface);
        $bpmnElement->setOwnerDocument($this->ownerDocument);
        $bpmnElement->setBpmnElement($this);
        if ($id) {
            $this->ownerDocument->indexBpmnElement($id, $bpmnElement);
        }
        $bpmnElement->setRepository($this->ownerDocument->getFactory());

        if ($bpmnElement instanceof CallableElementInterface) {
            $bpmnElement->setEngine($this->ownerDocument->getEngine());
        }

        if ($bpmnElement instanceof FlowNodeInterface) {
            $this->configureFlowNodeOwnership($bpmnElement);
        }

        $this->hydrateEntityProperties($bpmnElement, $mapProperties);

        return $bpmnElement;
    }

    /**
     * Attach container and process ownership for a flow node.
     *
     * @param FlowNodeInterface $bpmnElement
     */
    private function configureFlowNodeOwnership(FlowNodeInterface $bpmnElement)
    {
        $parentId = $this->parentNode->getAttribute('id');
        $parentInstance = $parentId ? $this->ownerDocument->getElementInstanceById($parentId) : null;
        $process = $this->resolveOwnerProcess($parentInstance);

        if ($parentInstance instanceof FlowElementsContainerInterface
            && !($parentInstance instanceof ProcessInterface)
            && $bpmnElement instanceof FlowElementInterface) {
            $bpmnElement->setContainer($parentInstance);
        }

        if ($process instanceof ProcessInterface) {
            $bpmnElement->setOwnerProcess($process);
            $bpmnElement->setProcess($process);
        }
    }

    /**
     * Load parent refs, attributes, body content and child elements.
     *
     * @param EntityInterface $bpmnElement
     * @param array $mapProperties
     */
    private function hydrateEntityProperties(EntityInterface $bpmnElement, array $mapProperties)
    {
        $this->loadParentRef($mapProperties, $bpmnElement);
        foreach ($this->attributes as $attribute) {
            $this->setBpmnPropertyRef($attribute, $mapProperties, $bpmnElement);
        }
        $this->loadBodyContent($mapProperties, $bpmnElement);
        $this->loadChildElements($bpmnElement, $mapProperties);
    }

    /**
     * Load child elements.
     *
     * @param EntityInterface $owner
     * @param array $mapProperties
     */
    private function loadChildElements(EntityInterface $owner, array $mapProperties)
    {
        foreach ($this->childNodes as $node) {
            if (!($node instanceof self)) {
                continue;
            }
            $bpmn = $node->getBpmnElementInstance($owner);
            if ($bpmn) {
                $this->setBpmnPropertyTo($bpmn, $node, $mapProperties, $owner);
            }
        }
    }

    /**
     * Set value of BPMN property.
     *
     * @param mixed $value
     * @param \ProcessMaker\Nayra\Storage\BpmnElement $node
     * @param array $mapProperties
     * @param \ProcessMaker\Nayra\Contracts\Bpmn\EntityInterface $to
     */
    private function setBpmnPropertyTo($value, self $node, array $mapProperties, EntityInterface $to)
    {
        foreach ($mapProperties as $name => $property) {
            list($multiplicity, $type) = $property;
            $isThisProperty = (is_string($type) && is_subclass_of($value, $type))
                || (is_array($type) && $node->namespaceURI === $type[0] && $node->localName === $type[1]);
            if ($isThisProperty && $multiplicity === 'n') {
                $to->addProperty($name, $value);
            } elseif ($isThisProperty && $multiplicity === '1') {
                $setter = 'set' . $name;
                method_exists($to, $setter) ? $to->$setter($value)
                    : $to->setProperty($name, $value);
            }
        }
    }

    /**
     * Set BPMN property reference.
     *
     * @param DOMAttr $node
     * @param array $mapProperties
     * @param EntityInterface $bpmnElement
     *
     * @return void
     */
    private function setBpmnPropertyRef(DOMAttr $node, array $mapProperties, EntityInterface $bpmnElement)
    {
        foreach ($mapProperties as $name => $property) {
            list($multiplicity, $type) = $property;
            $isThisProperty = (is_array($type) && ($node->namespaceURI === $type[0] || $node->namespaceURI === null)
                && $node->localName === $type[1]);
            if ($isThisProperty && $multiplicity == '1') {
                $id = $node->value;
                $ref = $this->ownerDocument->getElementInstanceById($id);
                $setter = 'set' . $name;
                method_exists($bpmnElement, $setter) ? $bpmnElement->$setter($ref)
                    : $bpmnElement->setProperty($name, $ref);

                return;
            }
            if ($node->name === $name && $property === BpmnDocument::IS_BOOLEAN) {
                $value = strtolower($node->value) === 'true';
                $setter = 'set' . $name;
                method_exists($bpmnElement, $setter) ? $bpmnElement->$setter($value)
                    : $bpmnElement->setProperty($name, $value);

                return;
            }
        }
        $setter = 'set' . $node->name;
        method_exists($bpmnElement, $setter) ? $bpmnElement->$setter($node->value)
            : $bpmnElement->setProperty($node->name, $node->value);
    }

    /**
     * Load body content.
     *
     * @param array $mapProperties
     * @param EntityInterface $bpmnElement
     */
    private function loadBodyContent(array $mapProperties, EntityInterface $bpmnElement)
    {
        foreach ($mapProperties as $name => $property) {
            list($multiplicity, $type) = $property;
            $isThisProperty = $type === BpmnDocument::DOM_ELEMENT_BODY;
            if ($isThisProperty && $multiplicity === '1') {
                $bpmnElement->setProperty($name, $this->textContent);
            }
        }
    }

    /**
     * Set value of BPMN property.
     *
     * @param array $mapProperties
     * @param \ProcessMaker\Nayra\Contracts\Bpmn\EntityInterface $bpmnElement
     */
    private function loadParentRef(array $mapProperties, EntityInterface $bpmnElement)
    {
        foreach ($mapProperties as $name => $property) {
            $isThisProperty = $property === BpmnDocument::PARENT_NODE;
            if ($isThisProperty) {
                $bpmnElement->setProperty($name, $this->parentNode->getBpmnElementInstance());
            }
        }
    }

    /**
     * Walk up from a parent BPMN instance to the owning Process.
     *
     * @param mixed $parentInstance
     *
     * @return ProcessInterface|null
     */
    private function resolveOwnerProcess($parentInstance)
    {
        $current = $parentInstance;
        while ($current) {
            if ($current instanceof ProcessInterface) {
                return $current;
            }
            if ($current instanceof FlowElementInterface && $current->getOwnerProcess()) {
                return $current->getOwnerProcess();
            }
            $current = method_exists($current, 'getContainer') ? $current->getContainer() : null;
        }

        return null;
    }
}
