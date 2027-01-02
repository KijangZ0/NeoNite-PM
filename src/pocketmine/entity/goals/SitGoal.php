<?php

/*
 * SitGoal - PHP port of the MCPE 0.14.3 SitGoal (EntityAISit).
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   SitGoal::canUse()     addr 0x004a1340
 *   SitGoal::start()      addr 0x004cf984
 *   SitGoal::stop()       addr 0x0049e338
 *   SitGoal::wantToSit()  addr 0x004d5ff4
 *   ctor(TamableAnimal*)  addr 0x004d5fc8  (flags MOVE|JUMP)
 *
 * Mob registrations (decompiled ctors): SitGoal(mob) at priority 3 for
 * Wolf (created by the TamableAnimal ctor), at priority 2 for Ocelot.
 *
 * A tamed pet that is not swimming and stands on the ground sits while
 * the "want to sit" command flag is set (or always when the owner is not
 * found). start/stop toggle TamableAnimal::setSitting, which drives the
 * 0.14 sitting data flag.
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;

class SitGoal extends Goal{

	/** @var Creature */
	private $mob;
	/** @var bool the "sit" command flag (set via wantToSit) */
	private $wantToSit = false;

	/**
	 * @param Creature $mob
	 */
	public function __construct(Creature $mob){
		$this->mob = $mob;
		$this->setRequiredControlFlags(Goal::FLAG_MOVE | Goal::FLAG_JUMP);
	}

	public function canUse(){
		if(!method_exists($this->mob, "isTamed") or !$this->mob->isTamed()){
			return false;
		}

		// Entity::isInsideOfWater (vtable +0x98)
		if($this->mob->isInsideOfWater()){
			return false;
		}

		// Mob+0x129 - the onGround byte
		$grounded = (bool) $this->mob->onGround;

		if($grounded and method_exists($this->mob, "getOwner")){
			$owner = $this->mob->getOwner();
			if($owner !== null){
				return $this->wantToSit;
			}
		}

		/*
		 * Vanilla's owner==null branch returns "sit anyway" (single
		 * player's owner is never away). On a server the owner id only
		 * survives the session it was tamed in (entity ids are
		 * reassigned on relog), so that branch re-sat the pet on every
		 * goal re-check and made un-sitting impossible - the sit
		 * COMMAND is the single source of truth.
		 */
		return $grounded and $this->wantToSit;
	}

	/**
	 * Java EntityAISit.continueExecuting() is the command flag alone -
	 * NOT canUse(). The Goal base class re-runs canUse(), which with
	 * an unreachable owner kept the goal "running" forever: the wolf
	 * stood up and sat right back down, stuck at sit.
	 *
	 * @return bool
	 */
	public function canContinueToUse(){
		return $this->wantToSit;
	}

	public function start(){
		$this->mob->getNavigation()->stop();

		if(method_exists($this->mob, "setSitting")){
			$this->mob->setSitting(true); // TamableAnimal::setSitting(1), vtable +0x3a0
		}
	}

	public function stop(){
		if(method_exists($this->mob, "setSitting")){
			$this->mob->setSitting(false); // TamableAnimal::setSitting(0)
		}
	}

	/**
	 * SitGoal::wantToSit(bool) - the taming "sit" command switch, also
	 * cleared by OcelotSitOnBlockGoal when the ocelot hops onto a chest.
	 *
	 * @param bool $wantToSit
	 */
	public function wantToSit($wantToSit){
		$this->wantToSit = (bool) $wantToSit;
	}

	/**
	 * @return bool
	 */
	public function isWantToSit(){
		return $this->wantToSit;
	}

	public function appendDebugInfo(&$builder){
		$builder .= "sit";
	}
}
