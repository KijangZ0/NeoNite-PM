<?php

/*
 * MoveControl - PHP port of the MCPE 0.14.3 MoveControl.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   MoveControl::setWantedPosition(Vec3 const&, float) addr 0x004d4874
 *   MoveControl::tick()                      addr 0x004d3cc8
 *   MoveControl::setSpeed(float)            addr 0x004d486c
 *   MoveControl::getWantedPosition()         addr 0x004d4870
 *
 * tick() (this+0x18 operation flag):
 *   - clears the mob's vertical jump request (setYya(0))
 *   - if a wanted position exists: rotate the mob towards the target
 *     by at most 30 deg/tick, set the AI walk speed
 *     (movementSpeed * wantedSpeed), and request a jump when the
 *     target is above and the horizontal distance is under 1 block.
 *
 * The engine-side motion itself is applied by PathNavigation in this
 * port (the PocketMine physics step consumes $motionX/$motionZ).
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;

class MoveControl{

        const WAIT = 0;
        const MOVE_TO = 1;

        /** @var Creature */
        private $mob;
        /** @var float */
        private $wantedX = 0.0;
        /** @var float */
        private $wantedY = 0.0;
        /** @var float */
        private $wantedZ = 0.0;
        /** @var float */
        private $speed = 1.0;
        /** @var int */
        private $operation = self::WAIT;

        public function __construct(Creature $mob){
                $this->mob = $mob;
        }

        /**
         * @param float $x
         * @param float $y
         * @param float $z
         * @param float $speed
         */
        public function setWantedPosition($x, $y, $z, $speed){
                $this->wantedX = $x;
                $this->wantedY = $y;
                $this->wantedZ = $z;
                $this->speed = $speed;
                $this->operation = self::MOVE_TO;
        }

        /**
         * @param float $speed
         */
        public function setSpeed($speed){
                $this->speed = $speed;
        }

        /**
         * @return float
         */
        public function getSpeed(){
                return $this->speed;
        }

        /**
         * @return bool
         */
        public function hasWanted(){
                return $this->operation === self::MOVE_TO;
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

        public function tick(){
                $mob = $this->mob;

                if($this->operation !== self::MOVE_TO){
                        return;
                }
                $this->operation = self::WAIT;

                $dx = $this->wantedX - $mob->x;
                $dy = $this->wantedY - (floor($mob->y + 0.5) + 0.0);
                $dz = $this->wantedZ - $mob->z;
                $distSq = $dx * $dx + $dz * $dz;

                if($distSq + $dy * $dy < 2.5e-7){
                        return;
                }

                /*
                 * Face the target, at most 30 deg per tick (decompiled clamp).
                 * Same yaw convention as LookControl: yaw 0 = +Z, and the
                 * heading for a direction (dx, dz) is -atan2(dx, dz).
                 */
                $targetYaw = -atan2($dx, $dz) * 180 / M_PI;
                $delta = fmod($targetYaw - $mob->yaw, 360.0);
                if($delta >= 180.0){
                        $delta -= 360.0;
                }
                if($delta < -180.0){
                        $delta += 360.0;
                }
                if($delta > 30.0){
                        $delta = 30.0;
                }
                if($delta < -30.0){
                        $delta = -30.0;
                }
                $mob->yaw = $mob->yaw + $delta;

                // AI walk speed: base speed * wanted speed multiplier
                $mob->setAiMoveSpeed($mob->getMovementSpeed() * $this->speed);

                // jump when the wanted position is higher and we are close horizontally
                if($dy > 0.0 and $distSq < 1.0){
                        $mob->getJumpControl()->jump();
                }
        }
}
