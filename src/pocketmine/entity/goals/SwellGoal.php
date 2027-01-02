<?php

/*
 * SwellGoal - PHP port of the MCPE 0.14.3 Creeper swell goal.
 *
 * The goal decides WHEN the creeper swells; the fuse itself ticks in
 * Creeper::swellTick() (synched as DATA_SWELL/OLD, exploding at 30
 * ticks). swellDir is stored on the mob through Creature::setSwellDir
 * (synched data 0x10).
 *
 * Behavior (Java 1.8 EntityAICreeperSwell equivalent):
 *   - canUse: already swelling, or the attack target is within 3
 *     blocks (surface-to-surface)
 *   - tick: swell while the target is within 7 blocks and visible,
 *     or while ignited by flint&steel (Creeper::_isIgnited keeps
 *     swelling without a target)
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;

class SwellGoal extends Goal{

	/** @var Creature the creeper */
	private $mob;
	/** @var Creature|null the captured attack target */
	private $target = null;
	/** @var bool flint&steel ignition (Creeper::_isIgnited) */
	private $ignited = false;

	/**
	 * @param Creature $mob
	 */
	public function __construct(Creature $mob){
		$this->mob = $mob;
		$this->setRequiredControlFlags(Goal::FLAG_MOVE);
	}

	public function canUse(){
		if($this->mob->getSwellDir() >= 1){
			return true;
		}

		$target = $this->mob->getTarget();
		if($target === null){
			return false;
		}

		$distSq = ($target->x - $this->mob->x) ** 2
			+ ($target->y - $this->mob->y) ** 2
			+ ($target->z - $this->mob->z) ** 2;

		$gap = sqrt($distSq) - ($target->width / 2.0) - ($this->mob->width / 2.0);

		return $gap < 3.0;
	}

	public function start(){
		$this->mob->getNavigation()->stop();
		$this->target = $this->mob->getTarget();
	}

	public function stop(){
		$this->target = null;
	}

	public function tick(){
		$target = $this->target;
		if($target !== null and ($target->closed or !$target->isAlive())){
			$target = null;
		}

		if($target === null){
			// Creeper::_isIgnited(): a flint&steel-ignited creeper
			// keeps swelling without a target
			if($this->ignited){
				$this->mob->setSwellDir(1);
				return;
			}
			$this->mob->setSwellDir(-1);
			return;
		}

		$distSq = ($target->x - $this->mob->x) ** 2
			+ ($target->y - $this->mob->y) ** 2
			+ ($target->z - $this->mob->z) ** 2;

		if($distSq <= 49.0 and $this->mob->getSensing()->canSee($target)){
			$this->mob->setSwellDir(1);
		}else{
			$this->mob->setSwellDir(-1);
		}
	}

	/**
	 * @return bool
	 */
	public function isIgnited(){
		return $this->ignited;
	}

	/**
	 * @param bool $ignited
	 */
	public function setIgnited($ignited){
		$this->ignited = (bool) $ignited;
	}

	public function appendDebugInfo(&$builder){
		$builder .= "swell";
	}
}
