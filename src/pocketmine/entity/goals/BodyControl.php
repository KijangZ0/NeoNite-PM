<?php

/*
 * BodyControl - PHP port of the MCPE 0.14.3 BodyControl.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   BodyControl::clientTick()   addr 0x004d3a70
 *   BodyControl::BodyControl(Mob&) (this+0x08 rotationTicker,
 *   this+0x0c lastHeadTurn)
 *
 * Behavior (Java 1.8 EntityBodyHelper equivalent, which the 0.14.3
 * binary matches):
 *   - while the mob is standing still, the BODY turns toward the head
 *     (up to 75 deg/tick), so a mob that stops to look or shoot at
 *     something turns its whole body to face it
 *   - once it has been standing for a while the turn rate settles
 *     down to 10 deg/tick (the standing "ramp" in the binary)
 *   - while the mob is moving, MoveControl owns the body yaw (the
 *     movement direction), so this control leaves it alone
 *   - the head may never deviate more than 90 deg from the body
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;

class BodyControl{

        /** @var Creature */
        private $mob;
        /** @var int */
        private $rotationTicker = 0;
        /** @var float */
        private $lastHeadTurn = 0.0;

        public function __construct(Creature $mob){
                $this->mob = $mob;
        }

        public function tick(){
                $mob = $this->mob;

                /*
                 * "Moving" is read from the motion rather than the
                 * position delta: lastX/lastZ only refresh in
                 * updateMovement() AFTER the physics step, so a
                 * position delta here is always zero.
                 */
                $moving = abs($mob->motionX) > 0.003 or abs($mob->motionZ) > 0.003;

                if($moving){
                        // moving: MoveControl owns the body yaw
                        $this->rotationTicker = 0;
                }else{
                        // standing: the body follows the head
                        if($this->rotationTicker < 10){
                                $this->rotationTicker++;
                        }
                        $maxTurn = $this->rotationTicker >= 10 ? 10.0 : 75.0;

                        $delta = $this->wrapDegrees($mob->headYaw - $mob->yaw);
                        if($delta > $maxTurn){
                                $delta = $maxTurn;
                        }
                        if($delta < -$maxTurn){
                                $delta = -$maxTurn;
                        }
                        if(abs($delta) > 0.01){
                                $mob->yaw = $this->wrapDegrees($mob->yaw + $delta);
                        }
                        $this->lastHeadTurn = $mob->yaw;
                }

                // the head can never deviate more than 90 deg from the body
                $twist = $this->wrapDegrees($mob->headYaw - $mob->yaw);
                if($twist > 90.0){
                        $mob->headYaw = $this->wrapDegrees($mob->yaw + 90.0);
                }elseif($twist < -90.0){
                        $mob->headYaw = $this->wrapDegrees($mob->yaw - 90.0);
                }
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
}
