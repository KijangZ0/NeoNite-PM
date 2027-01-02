<?php

/*
 * Sensing - PHP port of the MCPE 0.14.3 Sensing.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   Sensing::canSee(Entity const&)   addr 0x004fb880
 *
 * The original keeps two per-tick hash tables (visible /
 * visiblePredictable) that Mob::newServerAiStep clears at the start
 * of every AI step (the two list-wipe loops at the top of
 * newServerAiStep, addr 0x004d5324). This port caches the canSee
 * result per entity id in the same tick-scoped way.
 *
 * Line of sight uses the engine's ray tracer (BlockIterator over the
 * eye position towards the target eye position).
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\entity\Entity;
use pocketmine\math\Vector3;
use pocketmine\utils\BlockIterator;

class Sensing{

        /** @var Creature */
        private $mob;
        /** @var bool[] entity id => seen, valid for the current tick */
        private $seenCache = [];
        /** @var int */
        private $cacheTick = -1;

        public function __construct(Creature $mob){
                $this->mob = $mob;
        }

        public function clear(){
                $this->seenCache = [];
        }

        /**
         * @param Entity $entity
         *
         * @return bool
         */
        public function canSee(Entity $entity){
                if($entity->closed or !$entity->isAlive()){
                        return false;
                }

                $id = spl_object_hash($entity);
                if(isset($this->seenCache[$id])){
                        return $this->seenCache[$id];
                }

                $result = $this->rayTraceSee($entity);
                $this->seenCache[$id] = $result;
                return $result;
        }

        /**
         * @param Entity $entity
         *
         * @return bool
         */
        private function rayTraceSee(Entity $entity){
                $mob = $this->mob;
                $level = $mob->getLevel();

                $eye = new Vector3($mob->x, $mob->y + $mob->getEyeHeight(), $mob->z);
                $targetEye = new Vector3($entity->x, $entity->y + $entity->getEyeHeight() * 0.85, $entity->z);

                $dir = $targetEye->subtract($eye);
                $len = $dir->length();
                if($len < 0.0001){
                        return true;
                }
                if($len > 128){
                        return false;
                }
                $dir = $dir->divide($len);

                try{
                        $itr = new BlockIterator($level, $eye, $dir, 0, (int) ceil($len));
                        while($itr->valid()){
                                $itr->next();
                                $block = $itr->current();
                                if($block->getId() !== 0 and $block->isSolid()){
                                        return false;
                                }
                        }
                }catch(\Exception $e){
                        return false;
                }

                return true;
        }
}
