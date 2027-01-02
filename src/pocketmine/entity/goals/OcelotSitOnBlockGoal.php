<?php

/*
 * OcelotSitOnBlockGoal - PHP port of the MCPE 0.14.3 OcelotSitOnBlockGoal
 * (EntityAIOcelotSit).
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   OcelotSitOnBlockGoal::canUse()        addr 0x004bbb7c
 *   OcelotSitOnBlockGoal::isValidTarget() addr 0x004c7990
 *   OcelotSitOnBlockGoal::tick()          addr 0x004d6030
 *   OcelotSitOnBlockGoal::start()         addr 0x004d6018
 *   OcelotSitOnBlockGoal::stop()          addr 0x0049e300
 *   ctor(Mob*, float)                     addr 0x004d5cc8
 *     MoveToBlockGoal base ctor (Mob, speed, range, reach) with flags 5
 *
 * Mob registration (decompiled Ocelot ctor): OcelotSitOnBlockGoal(mob,
 * 0.8f) at priority 6. The base search range is not recoverable from the
 * listing (the 16 of RaidGardenGoal's identical base construction is used).
 *
 * A tamed, non-sitting ocelot looks for a chest (closed, with a block
 * entity), lit furnace or bed head with air above it, jumps onto it and
 * sits there; tick() clears the SitGoal's "want to sit" command flag and
 * refreshes the sitting state from isReachedTarget(). stop() calls
 * Goal::stop directly (NOT the MoveToBlockGoal override), so the found
 * target block is intentionally not cleared.
 */

namespace pocketmine\entity\goals;

use pocketmine\block\Block;
use pocketmine\entity\Creature;
use pocketmine\entity\Ocelot;
use pocketmine\math\Vector3;
use pocketmine\tile\Chest;

class OcelotSitOnBlockGoal extends MoveToBlockGoal{

	/** @var Ocelot|null */
	private $ocelot = null;

	/**
	 * @param Creature $mob
	 * @param float    $speed
	 */
	public function __construct(Creature $mob, $speed){
		parent::__construct($mob, $speed, 16);

		// ctor: keep the mob pointer only for a real ocelot (EntityType 0x5716)
		if($mob instanceof Ocelot){
			$this->ocelot = $mob;
		}
	}

	public function canUse(){
		if($this->ocelot === null){
			return false;
		}

		if(!method_exists($this->ocelot, "isTamed") or !$this->ocelot->isTamed()){
			return false;
		}

		if(method_exists($this->ocelot, "isSitting") and $this->ocelot->isSitting()){
			return false;
		}

		if($this->searchDelay > 0){
			$this->searchDelay--;
			return false;
		}

		$this->searchDelay = mt_rand(0, 199) + 200;

		$found = $this->findNearestBlock();
		if($found !== null){
			$this->targetBlock = $found;
			return true;
		}
		return false;
	}

	/**
	 * MoveToBlockGoal::_isTargetBlock - chest (closed), lit furnace or
	 * bed head with air above.
	 *
	 * @param \pocketmine\level\Level $level
	 * @param int                     $x
	 * @param int                     $y
	 * @param int                     $z
	 *
	 * @return bool
	 */
	protected function isTargetBlock($level, $x, $y, $z){
		if($level->getBlockIdAt($x, $y + 1, $z) !== Block::AIR){
			return false;
		}

		$id = $level->getBlockIdAt($x, $y, $z);

		if($id === Block::CHEST){
			$tile = $level->getTile(new Vector3($x, $y, $z));
			if(!$tile instanceof Chest){
				return false; // no block entity - not a usable chest
			}
			return count($tile->getInventory()->getViewers()) === 0; // ChestBlockEntity::getOpenCount() == 0
		}

		if($id === Block::BURNING_FURNACE){
			return true;
		}

		if($id === Block::BED_BLOCK){
			// BedBlock::isHeadPiece - the head half carries bit 0x08
			return ($level->getBlockDataAt($x, $y, $z) & 0x08) !== 0;
		}

		return false;
	}

	public function start(){
		parent::start();

		$this->clearSitCommand();
	}

	public function tick(){
		parent::tick();

		$this->clearSitCommand();

		if($this->ocelot !== null and method_exists($this->ocelot, "setSitting")){
			$this->ocelot->setSitting($this->isReachedTarget()); // TamableAnimal::setSitting(isReachedTarget())
		}
	}

	public function stop(){
		// the listing calls Goal::stop (NOT MoveToBlockGoal::stop), so the
		// target block deliberately survives the stop
		if($this->ocelot !== null and method_exists($this->ocelot, "setSitting")){
			$this->ocelot->setSitting(false); // TamableAnimal::setSitting(0)
		}
	}

	/**
	 * TamableAnimal::getSitGoal()->wantToSit(false) of the listing - the
	 * goal clears the owner's "sit" command while it chooses its own spot.
	 */
	private function clearSitCommand(){
		if($this->ocelot !== null and method_exists($this->ocelot, "getSitGoal")){
			$sitGoal = $this->ocelot->getSitGoal();
			if($sitGoal instanceof SitGoal){
				$sitGoal->wantToSit(false);
			}
		}
	}

	public function appendDebugInfo(&$builder){
		$builder .= "ocelot_sit_on_block";
	}
}
