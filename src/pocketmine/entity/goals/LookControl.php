<?php

/*
 * LookControl - PHP port of the MCPE 0.14.3 LookControl.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   LookControl::tick()                      addr 0x004ceef8
 *   LookControl::setLookAt(Entity*, float, float) addr 0x004d3f10
 *   LookControl::setLookAt(Vec3 const&, float, float) addr 0x004d455c
 *
 * Field map (this+0x04 mob, +0x08 deltaYaw, +0x0c deltaPitch,
 * +0x10 hasWanted, +0x14..0x1c look position):
 *   tick():
 *     - wanted == false -> pitch eases back to 0 by up to 10 deg/tick
 *     - wanted == true  -> aim the mob's xRot/yRot (pitch/yaw) at the
 *       target within the per-call delta clamps, then clamp the head
 *       rotation (bodyYaw) within +/-75 deg of the body when idle.
 *
 * PocketMine angle conventions differ from MCPE (yaw offset of 90
 * degrees and inverted pitch); this port applies the same math through
 * Living::getMyYaw()/getMyPitch() conventions already used by the
 * engine (yaw = -atan2-based angle, pitch = -asin-based angle).
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\entity\Entity;
use pocketmine\math\Vector3;

class LookControl{

        /** @var Creature */
        private $mob;

        /** @var float */
        private $deltaYaw = 40.0;
        /** @var float */
        private $deltaPitch = 40.0;
        /** @var bool */
        private $hasWanted = false;
        /** @var float */
        private $wantedX = 0.0;
        /** @var float */
        private $wantedY = 0.0;
        /** @var float */
        private $wantedZ = 0.0;

        public function __construct(Creature $mob){
                $this->mob = $mob;
        }

        /**
         * @return bool
         */
        public function hasWanted(){
                return $this->hasWanted;
        }

        /**
         * @return float
         */
        public function getWantedX(){
                return $this->wantedX;
        }

        /**
         * @return float
         */
        public function getWantedY(){
                return $this->wantedY;
        }

        /**
         * @return float
         */
        public function getWantedZ(){
                return $this->wantedZ;
        }

        /**
         * @param float $x
         * @param float $y
         * @param float $z
         * @param float $deltaYaw
         * @param float $deltaPitch
         */
        public function setLookAt($x, $y, $z, $deltaYaw = 20.0, $deltaPitch = 20.0){
                $this->wantedX = $x;
                $this->wantedY = $y;
                $this->wantedZ = $z;
                $this->deltaYaw = $deltaYaw;
                $this->deltaPitch = $deltaPitch;
                $this->hasWanted = true;
        }

        /**
         * @param Entity $entity
         * @param float  $deltaYaw
         * @param float  $deltaPitch
         */
        public function setLookAtEntity(Entity $entity, $deltaYaw = 20.0, $deltaPitch = 20.0){
                if($entity->isAlive()){
                        // non-mob targets aim at half height, mobs at head height
                        $y = $entity instanceof Creature ? $entity->y + $entity->getEyeHeight() : $entity->y + ($entity->height / 2);
                        $this->setLookAt($entity->x, $y, $entity->z, $deltaYaw, $deltaPitch);
                }
        }

        public function tick(){
                $mob = $this->mob;

                if(!$this->hasWanted){
                        // pitch eases back towards 0 (LookControl::tick first branch)
                        $diff = $this->wrapDegrees(-$mob->pitch);
                        $diff = $this->clamp($diff, -10.0, 10.0);
                        $mob->pitch = $mob->pitch + $diff;

                        // head eases back towards the body rotation
                        $diff = $this->wrapDegrees($mob->yaw - $mob->headYaw);
                        $diff = $this->clamp($diff, -10.0, 10.0);
                        $mob->headYaw = $mob->headYaw + $diff;
                }else{
                        $this->hasWanted = false;

                        $dx = $this->wantedX - $mob->x;
                        $dz = $this->wantedZ - $mob->z;
                        $dy = $this->wantedY - ($mob->y + $mob->getEyeHeight());

                        /*
                         * The head rotation, NOT the body yaw: MoveControl
                         * owns $mob->yaw for the walk direction. Writing the
                         * look angle into yaw made mobs stare at a target
                         * while their walk direction followed the same
                         * (wrong) angle - into walls.
                         */
                        $targetYaw = -atan2($dx, $dz) * 180 / M_PI;
                        $mob->headYaw = $this->updateRotation($mob->headYaw, $targetYaw, $this->deltaYaw);

                        // pitch target: same convention as Creature::getMyPitch()
                        $horizontal = sqrt($dx * $dx + $dz * $dz);
                        $targetPitch = -atan2($dy, $horizontal) * 180 / M_PI;
                        $mob->pitch = $this->updateRotation($mob->pitch, $targetPitch, $this->deltaPitch);
                }
        }

        /**
         * @param float $current
         * @param float $target
         * @param float $maxDelta
         *
         * @return float
         */
        private function updateRotation($current, $target, $maxDelta){
                $diff = $this->wrapDegrees($target - $current);
                if($diff > $maxDelta){
                        $diff = $maxDelta;
                }
                if($diff < -$maxDelta){
                        $diff = -$maxDelta;
                }
                return $current + $diff;
        }

        /**
         * @param float $angle
         *
         * @return float
         */
        private function wrapDegrees($angle){
                $angle = fmod($angle, 360.0);
                if($angle >= 180.0){
                        $angle -= 360.0;
                }
                if($angle < -180.0){
                        $angle += 360.0;
                }
                return $angle;
        }

        /**
         * @param float $value
         * @param float $min
         * @param float $max
         *
         * @return float
         */
        private function clamp($value, $min, $max){
                return $value < $min ? $min : ($value > $max ? $max : $value);
        }
}
