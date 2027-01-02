<?php

/*
 * RabbitPanicGoal - PHP port of the MCPE 0.14.3 RabbitPanicGoal.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   RabbitPanicGoal::tick()           addr 0x0050d568
 *   appendDebugInfo("RabbitPanicGoal") addr 0x005023e8
 *
 * Registration (decompiled Rabbit ctor addr 0x00541b78): a PanicGoal
 * object of speed 2.2f whose vtable is swapped to RabbitPanicGoal's
 * (allocation 0x20, mob pointer stored past the PanicGoal fields), added
 * at priority 1. Only tick() is overridden; everything else is
 * inherited from PanicGoal.
 *
 * The rabbit variant of the panic goal keeps forcing the panic speed
 * onto both the navigation and the move control every tick (the same
 * effect as Rabbit::setSpeedModifier), because the rabbit's own AI step
 * (Rabbit::newServerAiStep) reads MoveControl::getSpeed() to pick the
 * jump type. PanicGoal's fields are private in the PHP base, so the
 * subclass keeps its own copies of the mob and speed references.
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;

class RabbitPanicGoal extends PanicGoal{

	/** @var Creature */
	private $rabbit;
	/** @var float */
	private $panicSpeed;

	/**
	 * @param Creature $mob
	 * @param float    $speed
	 */
	public function __construct(Creature $mob, $speed){
		parent::__construct($mob, $speed);
		$this->rabbit = $mob;
		$this->panicSpeed = (float) $speed;
	}

	public function tick(){
		// Goal::tick() of the listing is a no-op; the rabbit variant does
		// not re-path like PanicGoal::tick(), it only refreshes the speeds
		$this->rabbit->getNavigation()->setSpeed($this->panicSpeed);
		$this->rabbit->getMoveControl()->setSpeed($this->panicSpeed);
	}

	public function appendDebugInfo(&$builder){
		$builder .= "RabbitPanicGoal";
	}
}
