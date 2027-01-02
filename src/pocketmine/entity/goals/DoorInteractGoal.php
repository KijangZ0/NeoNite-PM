<?php

/*
 * DoorInteractGoal - PHP port of the MCPE 0.14.3 DoorInteractGoal base.
 *
 * Reconstructed from libminecraftpe.so (Ghidra), job 020:
 *   DoorInteractGoal ctor (PathfinderMob&) - flags MOVE(1)
 *   DoorInteractGoal::canUse()       - door of a nearby door block
 *   DoorInteractGoal::canContinueToUse() - has door, door still valid
 *   DoorInteractGoal::tick()          - stand on the door's front side
 *   DoorInteractGoal::_isDoor(Vec3)   - door block test
 *
 * Subclasses: OpenDoorGoal (toggles open), BreakDoorGoal (zombie).
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\math\Vector3;

abstract class DoorInteractGoal extends Goal{

        const DOOR_BLOCK = 64; // wooden door

        /** @var Creature */
        protected $mob;
        /** @var Vector3|null */
        protected $doorPos = null;
        /** @var bool */
        protected $hasDoor = false;
        /** @var int */
        protected $entityPosX = 0;
        protected $entityPosZ = 0;

        public function __construct(Creature $mob){
                $this->mob = $mob;
                $this->setRequiredControlFlags(Goal::FLAG_MOVE);
        }

        public function canUse(){
                $this->hasDoor = false;
                if($this->mob->getNoActionTime() > 100 or $this->mob->getTarget() !== null){
                        return false;
                }

                // scan for a door within 5 blocks horizontally
                $x = (int) floor($this->mob->x);
                $y = (int) floor($this->mob->y);
                $z = (int) floor($this->mob->z);
                for($dx = -5; $dx <= 5; $dx++){
                        for($dy = -2; $dy <= 2; $dy++){
                                for($dz = -5; $dz <= 5; $dz++){
                                        if($this->isDoor($this->mob->getLevel(), $x + $dx, $y + $dy, $z + $dz)){
                                                $this->doorPos = new Vector3($x + $dx, $y + $dy, $z + $dz);
                                                return true;
                                        }
                                }
                        }
                }
                return false;
        }

        /**
		 * @param \pocketmine\level\Level $level
		 * @param int                     $x
		 * @param int                     $y
		 * @param int                     $z
		 *
		 * @return bool
		 */
        protected function isDoor($level, $x, $y, $z){
                return $level->getBlockIdAt($x, $y, $z) === self::DOOR_BLOCK;
        }

        public function canContinueToUse(){
                if(!$this->hasDoor){
                        return false;
                }
                $p = $this->doorPos;
                $level = $this->mob->getLevel();
                if($this->mob->distanceSquared($p) > 100.0){ // too far
                        $this->hasDoor = false;
                        return false;
                }
                if($level->getBlockIdAt($p->x, $p->y, $p->z) !== self::DOOR_BLOCK){
                        $this->hasDoor = false;
                        return false;
                }
                return true;
        }

        public function start(){
                $this->hasDoor = true;
                $this->entityPosX = (int) floor($this->mob->x);
                $this->entityPosZ = (int) floor($this->mob->z);
                $this->onDoorFound();
        }

        protected function onDoorFound(){
        }

        public function tick(){
                $p = $this->doorPos;
                if($p === null){
                        return;
                }
                $level = $this->mob->getLevel();

                // stand on the side of the door the mob came from
                $sideX = $p->x + 0.5;
                $sideZ = $p->z + 0.5;
                if($this->entityPosX < $p->x){
                        $sideX -= 0.8;
                }elseif($this->entityPosX > $p->x){
                        $sideX += 0.8;
                }
                if($this->entityPosZ < $p->z){
                        $sideZ -= 0.8;
                }elseif($this->entityPosZ > $p->z){
                        $sideZ += 0.8;
                }

                $this->mob->getNavigation()->moveTo($sideX, $p->y, $sideZ, $this->getSpeed());

                // once close, run the subclass action (open/break)
                if($this->mob->distanceSquared(new Vector3($sideX, $p->y, $sideZ)) < 1.2){
                        $this->actOnDoor($level, (int) $p->x, (int) $p->y, (int) $p->z);
                }
        }

        /**
		 * @return float
		 */
        protected function getSpeed(){
                return $this->mob->getMovementSpeed();
        }

        /**
		 * Subclass hook - called when standing next to the door.
		 *
		 * @param \pocketmine\level\Level $level
		 * @param int                     $x
		 * @param int                     $y
		 * @param int                     $z
		 */
        abstract protected function actOnDoor($level, $x, $y, $z);

        public function appendDebugInfo(&$builder){
                $builder .= "door";
        }
}
